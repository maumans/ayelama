param([string]$Source, [string]$Cible, [string]$Spec)

# Applique une liste d'opérations Word à une copie du document. Chaque opération qui ne trouve
# pas sa cible fait ÉCHOUER le script : un remplacement silencieusement manqué laisserait une
# donnée réelle dans le gabarit.
$ErrorActionPreference = 'Stop'
$ops = Get-Content -LiteralPath $Spec -Raw -Encoding UTF8 | ConvertFrom-Json
Copy-Item -LiteralPath $Source -Destination $Cible -Force

$word = New-Object -ComObject Word.Application
$word.Visible = $false; $word.DisplayAlerts = 0; $word.AutomationSecurity = 3
$journal = @()
try {
    $doc = $word.Documents.Open($Cible, $false, $false)
    $doc.TrackRevisions = $false

    function Trouver($texte, $debut = 0) {
        $r = $doc.Content
        $r.SetRange($debut, $doc.Content.End)
        $f = $r.Find
        $f.ClearFormatting(); $f.Text = $texte; $f.Forward = $true; $f.Wrap = 0
        $f.MatchCase = $true; $f.MatchWildcards = $false
        if ($f.Execute()) { return $r } else { return $null }
    }
    function Paragraphe($texte, $debut = 0) {
        $r = Trouver $texte $debut
        if (-not $r) { throw "Introuvable : « $texte »" }
        return $r.Paragraphs.Item(1)
    }
    function RemplacerDans($range, $de, $par) {
        $n = 0
        while ($true) {
            $r = $doc.Range($range.Start, $range.End)
            $f = $r.Find
            $f.ClearFormatting(); $f.Replacement.ClearFormatting()
            $f.Text = $de; $f.Forward = $true; $f.Wrap = 0; $f.MatchCase = $true; $f.MatchWildcards = $false
            if (-not $f.Execute()) { break }
            if ($script:segments) {
                $debut = $r.Start
                for ($k = $script:segments.Count - 1; $k -ge 0; $k--) {
                    $sg = $script:segments[$k]
                    $doc.Range($debut + [int]$sg[0], $debut + [int]$sg[0] + [int]$sg[1]).Text = [string]$sg[2]
                }
            } else {
                $r.Text = $par
            }
            $n++
            if ($script:premier) { break }
            if ($n -gt 50) { throw "Boucle : « $de »" }
        }
        return $n
    }

    foreach ($op in $ops) {
        if ($op.r) {
            $script:premier = [bool]$op.premier
            $script:segments = New-Object System.Collections.ArrayList
            if ($op.segments) { foreach ($sg in $op.segments) { [void]$script:segments.Add($sg) } }
            if ($op.dans) {
                $p = Paragraphe $op.dans
                $n = RemplacerDans $p.Range $op.r $op.p
            } else {
                $n = RemplacerDans $doc.Content $op.r $op.p
            }
            if ($n -eq 0) { throw "Rien à remplacer : « $($op.r) »" + $(if ($op.dans) { " dans « $($op.dans) »" } else { '' }) }
            if ($op.n -and $n -ne [int]$op.n) { throw "« $($op.r) » : $n remplacement(s), $($op.n) attendu(s)" }
            $journal += "r x$n  $($op.r)"
        }
        elseif ($op.supprimer) {
            # `et_suivants` : la plage continue sur les paragraphes suivants (lignes vides comprises,
            # qu'aucune recherche ne sait désigner).
            $p = Paragraphe $op.supprimer
            $fin = $p
            for ($k = 0; $k -lt [int]$op.et_suivants; $k++) { $fin = $fin.Next(1) }
            $doc.Range($p.Range.Start, $fin.Range.End).Delete() | Out-Null
            $journal += "suppr  $($op.supprimer)" + $(if ($op.et_suivants) { " +$($op.et_suivants)" } else { '' })
        }
        elseif ($op.supprimerApres) {
            # Plage qui commence par une ligne vide : ancrée sur le paragraphe qui la précède.
            $p = Paragraphe $op.supprimerApres
            $debut = $p.Next(1)
            $fin = $debut
            for ($k = 1; $k -lt [int]$op.nombre; $k++) { $fin = $fin.Next(1) }
            $doc.Range($debut.Range.Start, $fin.Range.End).Delete() | Out-Null
            $journal += "suppr> $($op.supprimerApres) x$($op.nombre)"
        }
        elseif ($op.supprimerLigne) {
            $r = Trouver $op.supprimerLigne
            if (-not $r) { throw "Ligne introuvable : « $($op.supprimerLigne) »" }
            $r.Rows.Item(1).Delete()
            $journal += "ligne  $($op.supprimerLigne)"
        }
        elseif ($op.bloc) {
            $deb = Paragraphe $op.debut
            $debStart = $deb.Range.Start
            $fin = Paragraphe $op.fin $debStart
            # `fin_plus` : le bloc s'étend sur les paragraphes qui suivent `fin` — la ligne vide
            # qui sépare deux associés dans l'acte de l'étude, qu'aucune recherche ne désigne.
            for ($k = 0; $k -lt [int]$op.fin_plus; $k++) { $fin = $fin.Next(1) }
            # Fermeture d'abord : insérer avant décalerait les positions de fin.
            # ⚠️ Le marqueur se crée en **coupant `fin` à la fin de son texte**, et non par
            # `InsertParagraphAfter()` sur le paragraphe entier : celui-ci donnait au marqueur la
            # forme du paragraphe **suivant** et au suivant celle de `fin` — un titre vide après le
            # bloc devenait « Normal », le marqueur « Titre 1 » (statuts SA, 2026-12-11). Coupé, le
            # marqueur garde la marque de paragraphe de `fin`, et le suivant n'est pas touché.
            # Le marqueur se retrouve par sa **position** : l'objet `$fin` s'étend après la coupe, et
            # son `Next(1)` désignait alors le paragraphe suivant — qui était écrasé.
            $coupe = $fin.Range.End
            $doc.Range($coupe - 1, $coupe - 1).InsertParagraphAfter()
            $apres = $doc.Range($coupe, $coupe).Paragraphs.Item(1)
            $r = $doc.Range($apres.Range.Start, $apres.Range.End - 1); $r.Text = '${/' + $op.bloc + '}'
            $deb = Paragraphe $op.debut ($debStart - 1)
            $deb.Range.InsertParagraphBefore()
            $avant = $deb.Previous(1)
            # Le paragraphe inséré avant hérite du style du premier paragraphe du bloc.
            $r = $doc.Range($avant.Range.Start, $avant.Range.End - 1); $r.Text = '${' + $op.bloc + '}'
            $journal += "bloc   $($op.bloc)"
        }
        elseif ($op.supprimerDepuis) {
            $p = Paragraphe $op.supprimerDepuis
            $doc.Range($p.Range.Start, $doc.Content.End).Delete() | Out-Null
            $journal += "fin-   $($op.supprimerDepuis)"
        }
        elseif ($op.blocJusquALaFin) {
            $n = $doc.Paragraphs.Count
            $dernier = $doc.Paragraphs.Item($n)
            $dernier.Range.InsertParagraphAfter()
            $dernier = $doc.Paragraphs.Item($doc.Paragraphs.Count)
            $r = $doc.Range($dernier.Range.Start, $dernier.Range.End - 1); $r.Text = '${/' + $op.blocJusquALaFin + '}'
            $deb = Paragraphe $op.debut
            $deb.Range.InsertParagraphBefore()
            $avant = $deb.Previous(1)
            $r = $doc.Range($avant.Range.Start, $avant.Range.End - 1); $r.Text = '${' + $op.blocJusquALaFin + '}'
            $journal += "blocF  $($op.blocJusquALaFin)"
        }
        elseif ($op.maigre) {
            # Le paragraphe entier en maigre — un `paragraphe`/`texte` prend la graisse de son
            # premier caractère, et une comparution entière sortait en gras (statuts SA, 2026-12-11).
            $p = Paragraphe $op.maigre
            $p.Range.Font.Bold = 0
            $journal += "maigre $($op.maigre)"
        }
        elseif ($op.gras) {
            # Ce texte seul en gras : le nom d'un comparant, comme l'étude l'écrit.
            $r = Trouver $op.gras
            if (-not $r) { throw "Introuvable : « $($op.gras) »" }
            $r.Font.Bold = 1
            $journal += "gras   $($op.gras)"
        }
        elseif ($op.paragraphe) {
            $p = Paragraphe $op.paragraphe
            $r = $doc.Range($p.Range.Start, $p.Range.End - 1); $r.Text = $op.texte
            $journal += "parag  $($op.paragraphe)"
        }
        else { throw "Opération inconnue : $($op | ConvertTo-Json -Compress)" }
    }

    $doc.Save()
    $doc.Close($false)
    $journal | ForEach-Object { $_ }
    "OK $Cible"
}
catch {
    "ECHEC : $($_.Exception.Message)"
    $journal | ForEach-Object { "  fait: $_" }
    try { $doc.Close($false) } catch {}
    exit 1
}
finally { try { $word.Quit() } catch {} }
