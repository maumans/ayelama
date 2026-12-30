<?php

namespace App\Services;

use App\Enums\CategorieActe;
use App\Support\DatesDonnees;
use App\Support\FormatNombre;
use App\Support\LibellesQuestionnaires;
use Illuminate\Support\Str;

use App\Models\Dossier;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

/**
 * Génère à la demande (jamais persisté en GED, toujours regénéré depuis les données
 * courantes) le PDF récapitulatif du questionnaire d'un dossier — destiné à être
 * imprimé et signé par le client, avant d'être re-téléversé comme preuve d'accord
 * via DossierController::televerserAccordClient().
 *
 * Pour les SARL et SARLU, produit une reproduction fidèle du document officiel
 * physique du cabinet (QUESTIONNAIRE SARL OK.pdf), sur 2 pages avec toutes les
 * mentions légales, checklist et blocs d'information.
 */
class FicheRecueilPdfService
{
    /**
     * @param array{image: string, signataire: string, date: string, empreinte: string}|null $signature
     *        Signature recueillie à l'écran (R23) : remplit les lignes « Date » et « Signature »
     *        de la fiche. Sans elle, la fiche sort vierge, à imprimer et faire signer.
     */
    public function genererPdf(Dossier $dossier, ?array $signature = null): string
    {
        $dossier->loadMissing(['typeActe', 'questionnaire', 'parties.client', 'societe']);

        if ($this->isSarl($dossier)) {
            $pdf = $this->genererPdfSarl($dossier, $signature);
        } else {
            $pdf = $this->genererPdfGenerique($dossier, $signature);
        }

        $chemin = 'fiches-recueil/' . $dossier->reference . '/fiche_' . ($signature ? 'signee_' : '') . time() . '.pdf';
        Storage::disk('public')->put($chemin, $pdf->output());

        return $chemin;
    }

    public function isSarl(Dossier $dossier): bool
    {
        $code = $dossier->typeActe?->code ?? '';
        if (in_array($code, ['SOC-SARL', 'SOC-SARLU'])) {
            return true;
        }

        $forme = $this->getFormeSociete($dossier);
        if (in_array($forme, ['SARL', 'SARLU'])) {
            return true;
        }

        $label = $dossier->typeActe?->label ?? '';
        if (stripos($label, 'SARL') !== false) {
            return true;
        }

        return false;
    }

    private function getFormeSociete(Dossier $dossier): string
    {
        $forme = $dossier->societe?->forme;
        if (is_object($forme)) {
            return $forme->value ?? (string) $forme;
        }
        return (string) ($forme ?? '');
    }

    private function genererPdfSarl(Dossier $dossier, ?array $signature = null)
    {
        $donnees = $dossier->questionnaire?->donnees ?? [];

        $officeNom   = Setting::get('office_nom', 'Maître Ayelama BAH');
        $officeEmail = Setting::get('office_email', 'ayelama.bah@notaire-guinee.com');

        // a) Dénomination
        $denomination = $donnees['soc.denomination'] ?? $dossier->societe?->nom ?? $dossier->objet ?? '';
        $sigle = $donnees['soc.sigle'] ?? $dossier->societe?->sigle ?? null;
        if (!empty($sigle) && stripos($denomination, "({$sigle})") === false) {
            $denomination .= ' (' . $sigle . ')';
        }

        // b) Siège social
        $partsSiege = array_filter([
            $donnees['soc.siege_quartier'] ?? $dossier->societe?->quartier ?? null,
            $donnees['soc.siege_commune']  ?? $dossier->societe?->commune  ?? null,
            $donnees['soc.siege_ville']    ?? $dossier->societe?->ville    ?? null,
        ]);
        $siegeSocial = !empty($partsSiege) ? implode(', ', $partsSiege) : ($dossier->societe?->adresse ?? '');

        // c) Email
        $emailSociete = $donnees['soc.email_societe'] ?? $dossier->societe?->email ?? '';

        // d) Capital social
        $capitalChiffres = $donnees['soc.capital_chiffres'] ?? $dossier->societe?->capital_social ?? null;
        $nbParts         = $donnees['soc.nombre_parts'] ?? null;
        $valNominale     = $donnees['soc.valeur_nominale_chiffres'] ?? null;

        $capitalSocial = '';
        if ($capitalChiffres) {
            $capitalFormate = FormatNombre::milliers(round((float) $capitalChiffres));
            $lettres = class_exists(NombreEnLettres::class)
                ? mb_convert_case(mb_strtolower(NombreEnLettres::convertir((float) $capitalChiffres, ''), 'UTF-8'), MB_CASE_TITLE, 'UTF-8')
                : '';

            $capitalSocial = $capitalFormate . ' GNF';
            if (!empty($lettres)) {
                $capitalSocial .= ' (' . $lettres . ' Francs Guinéens)';
            }
            if ($nbParts && $valNominale) {
                $capitalSocial .= ', divisé en ' . FormatNombre::milliers(round((float) $nbParts)) . ' parts de ' . FormatNombre::milliers(round((float) $valNominale)) . ' GNF chacune';
            } elseif ($nbParts) {
                $capitalSocial .= ', divisé en ' . FormatNombre::milliers(round((float) $nbParts)) . ' parts';
            }
        }

        // e) Répartition du capital
        $repartitionAssocies = [];
        $formeStr = $this->getFormeSociete($dossier);
        $isSarlu = ($dossier->typeActe?->code === 'SOC-SARLU') || ($formeStr === 'SARLU');

        // Récupération de l'associé unique si SARLU
        $ppNom = $donnees['pp.prenom_nom'] ?? null;
        $ppCiv = $donnees['pp.civilite'] ?? '';
        $partieAssocieUnique = $dossier->parties->firstWhere('role', 'associe_unique')
            ?? $dossier->parties->firstWhere('role', 'associe');

        $nomAssocieUnique = trim(($ppCiv ? $ppCiv . ' ' : '') . ($ppNom ?: ($partieAssocieUnique?->nom ?? '')));

        if ($isSarlu && !empty($nomAssocieUnique)) {
            $detailsParts = [];
            if ($nbParts) {
                $detailsParts[] = FormatNombre::milliers(round((float) $nbParts)) . ' parts';
            }
            if ($capitalChiffres) {
                $detailsParts[] = FormatNombre::milliers(round((float) $capitalChiffres)) . ' GNF (100 %)';
            }
            $repartitionAssocies[] = $nomAssocieUnique . (!empty($detailsParts) ? ' : ' . implode(' — ', $detailsParts) : '');
        } elseif (isset($donnees['associes']) && is_array($donnees['associes']) && count($donnees['associes']) > 0) {
            foreach ($donnees['associes'] as $associe) {
                $nomAssoc = trim(($associe['civilite'] ?? '') . ' ' . ($associe['nom'] ?? ''));
                if ($nomAssoc === '') continue;
                $p = $associe['parts_chiffres'] ?? null;
                $repartitionAssocies[] = $nomAssoc . ($p ? ' : ' . FormatNombre::milliers(round((float) $p)) . ' parts' : '');
            }
        } elseif (isset($donnees['actionnaires']) && is_array($donnees['actionnaires']) && count($donnees['actionnaires']) > 0) {
            // SA et SAU : le bloc `actionnaires`, en **actions**. La carte restait vide (2026-12-22).
            foreach ($donnees['actionnaires'] as $actionnaire) {
                $nomAct = trim((($actionnaire['civilite'] ?? '') === 'Société' ? '' : ($actionnaire['civilite'] ?? '')) . ' ' . ($actionnaire['nom'] ?? ''));
                if ($nomAct === '') continue;
                $a = $actionnaire['actions_chiffres'] ?? null;
                $repartitionAssocies[] = $nomAct . ($a ? ' : ' . FormatNombre::milliers(round((float) $a)) . ' actions' : '');
            }
        } else {
            $partiesAssocies = $dossier->parties->whereIn('role', ['associe', 'associe_unique', 'actionnaire']);
            foreach ($partiesAssocies as $p) {
                $nomAssoc = $p->nom;
                $parts = $p->parts;
                $repartitionAssocies[] = $nomAssoc . ($parts ? ' : ' . FormatNombre::milliers(round((float) $parts)) . ' parts' : '');
            }
        }

        // f) Objet social
        $objetSocial = $donnees['soc.objet_social'] ?? $dossier->societe?->objet_social ?? $dossier->objet ?? '';
        $objetSocialLignes = [];
        if (!empty($objetSocial)) {
            $lignesBrutes = preg_split('/[\r\n]+/', (string) $objetSocial);
            foreach ($lignesBrutes as $ligne) {
                $ligne = trim($ligne, " \t\n\r\0\x0B•-");
                if ($ligne !== '') {
                    $objetSocialLignes[] = $ligne;
                }
            }
        }

        // g) Gérant(s)
        $gerants = [];
        $gerantEstDifferent = !empty($donnees['ger.est_different']);

        if ($isSarlu) {
            if (!$gerantEstDifferent) {
                if (!empty($nomAssocieUnique)) {
                    $gerants[] = $nomAssocieUnique;
                }
            } else {
                $gerantNom = trim(($donnees['ger.civilite'] ?? '') . ' ' . ($donnees['ger.prenom_nom'] ?? ''));
                if (!empty($gerantNom)) {
                    $gerants[] = $gerantNom;
                }
            }
        } elseif (isset($donnees['gerants']) && is_array($donnees['gerants']) && count($donnees['gerants']) > 0) {
            foreach ($donnees['gerants'] as $gerant) {
                $gNom = trim(($gerant['civilite'] ?? '') . ' ' . ($gerant['prenom_nom'] ?? ''));
                if ($gNom !== '') {
                    $gerants[] = $gNom;
                }
            }
        } else {
            $partiesGerants = $dossier->parties->where('role', 'gerant');
            foreach ($partiesGerants as $p) {
                $gerants[] = $p->nom;
            }
        }

        // Coordonnées pour la checklist gérant
        if ($isSarlu && !$gerantEstDifferent) {
            $situationMatrimonialeGerant = $donnees['pp.situation_matrimoniale'] ?? '';
            $telephoneGerant = $donnees['pp.telephone'] ?? $donnees['soc.telephone_societe'] ?? '';
            $emailGerant     = $donnees['pp.email'] ?? $donnees['soc.email_societe'] ?? '';
        } else {
            $situationMatrimonialeGerant = $donnees['ger.situation_matrimoniale'] ?? '';
            $telephoneGerant = $donnees['ger.telephone'] ?? $donnees['soc.telephone_societe'] ?? '';
            $emailGerant     = $donnees['ger.email'] ?? $donnees['soc.email_societe'] ?? '';
        }

        // h) Organes de contrôle
        $commissaireComptes = $donnees['soc.commissaire_titulaire']
            ?? $donnees['cac_titulaire.prenom_nom']
            ?? '';

        // Informations diverses & régime fiscal
        $regimeFiscalReference = $donnees['soc.regime_fiscal_reference'] ?? '';

        return Pdf::loadView('fiches_recueil.sarl_pdf', [
            'dossier'                      => $dossier,
            'officeNom'                    => $officeNom,
            'officeEmail'                  => $officeEmail,
            'denomination'                 => $denomination,
            'siegeSocial'                  => $siegeSocial,
            'emailSociete'                 => $emailSociete,
            'capitalSocial'                => $capitalSocial,
            'repartitionAssocies'          => $repartitionAssocies,
            'objetSocialLignes'            => $objetSocialLignes,
            'gerants'                      => $gerants,
            'situationMatrimonialeGerant'  => $situationMatrimonialeGerant,
            'telephoneGerant'              => $telephoneGerant,
            'emailGerant'                  => $emailGerant,
            'commissaireComptes'           => $commissaireComptes,
            'regimeFiscalReference'        => $regimeFiscalReference,
            'signature'                    => $signature,
        ]);
    }

    private function genererPdfGenerique(Dossier $dossier, ?array $signature = null)
    {
        return Pdf::loadView('fiches_recueil.pdf', $this->donneesGeneriques($dossier, $signature));
    }

    /**
     * Ce que la fiche générique imprime : sections et libellés **du formulaire**, dans son ordre.
     *
     * Ils venaient des clés (« PP », « Lieu de », « Prix vente chiffres ») sur une feuille que le
     * client signe. Une clé que le formulaire ne connaît plus — un dossier ancien — garde son libellé
     * d'avant, sous « Autres informations » : ce qui a été saisi ne disparaît pas de la fiche.
     *
     * @return array<string, mixed>
     */
    public function donneesGeneriques(Dossier $dossier, ?array $signature = null): array
    {
        $donnees = LibellesQuestionnaires::avecCases($dossier->questionnaire?->donnees ?? [], $dossier->typeActe?->code);
        $groupes = [];
        $lues    = [];

        foreach (LibellesQuestionnaires::sections($dossier->typeActe?->code) as $section) {
            $titre = $section['section'] ?? 'Informations générales';

            foreach ($section['champs'] as $champ) {
                $cle = $champ['id'];
                $lues[$cle] = true;
                $valeur = $donnees[$cle] ?? null;

                if (is_array($valeur) && array_is_list($valeur)) {
                    $groupes = [...$groupes, ...$this->groupesDuBloc($champ['label'], $valeur, $champ['champs'] ?? [])];
                } elseif (! is_array($valeur) && $valeur !== null && $valeur !== '') {
                    $groupes[$titre][] = $this->ligne($cle, $champ['label'], $valeur);
                }
            }
        }

        foreach (array_diff_key($donnees, $lues) as $cle => $valeur) {
            if (self::estCalculee((string) $cle)) {
                continue;
            }

            if (is_array($valeur) && array_is_list($valeur)) {
                $groupes = [...$groupes, ...$this->groupesDuBloc($this->libelleDepuisCle((string) $cle), $valeur, [])];
            } elseif (! is_array($valeur) && $valeur !== null && $valeur !== '') {
                $groupes['Autres informations'][] = $this->ligne((string) $cle, $this->libelleDepuisCle((string) $cle), $valeur);
            }
        }

        $roles = LibellesQuestionnaires::roles($dossier->typeActe?->code);

        return [
            'dossier'     => $dossier,
            'groupes'     => $groupes,
            'roles'       => $dossier->parties->mapWithKeys(fn ($p) => [
                $p->role => $roles[$p->role] ?? $this->libelleDepuisCle((string) $p->role),
            ])->all(),
            'signataires' => $this->signataires($dossier, $signature),
            'signature'   => $signature,
        ];
    }

    /**
     * Un bloc répétable — associés, dirigeants — devient un groupe par ligne.
     *
     * @param  array<int, mixed>  $lignes
     * @param  array<int, array{id: string, label: string}>  $champs
     * @return array<string, array<int, array{label: string, valeur: string}>>
     */
    private function groupesDuBloc(string $titre, array $lignes, array $champs): array
    {
        $libelles = array_column($champs, 'label', 'id');
        $groupes  = [];

        foreach ($lignes as $i => $ligne) {
            if (! is_array($ligne)) {
                continue;
            }
            // Ordre du formulaire d'abord, puis ce qu'il ne connaît plus.
            foreach ([...array_intersect_key(array_replace($libelles, $ligne), $libelles), ...$ligne] as $champ => $v) {
                if (! array_key_exists($champ, $ligne) || is_array($v) || $v === null || $v === '' 
                    || (! isset($libelles[$champ]) && self::estCalculee((string) $champ))) {
                    continue;
                }
                $groupes[$titre . ' n° ' . ($i + 1)][] = $this->ligne(
                    (string) $champ,
                    $libelles[$champ] ?? $this->libelleDepuisCle((string) $champ),
                    $v,
                );
            }
        }

        return $groupes;
    }

    /**
     * Valeur que personne n'a saisie : la projection d'un représentant sous tous les noms que les
     * modèles attendent, sa phrase de comparution, un repère de l'écran (`__saisieLibre`). Le client
     * signe ce qu'il a déclaré, pas ces copies. Ne vaut que pour une clé absente du formulaire.
     */
    private static function estCalculee(string $cle): bool
    {
        return preg_match('/^__|(^|\.)(repr_\w+|comparution)$/', $cle) === 1;
    }

    /**
     * Une ligne de la fiche. Un montant s'écrit avec ses séparateurs et sa devise ; la devise, que le
     * formulaire met dans le libellé (« Prix de vente (GNF) »), passe alors à côté du nombre.
     *
     * @return array{label: string, valeur: string}
     */
    private function ligne(string $cle, string $libelle, mixed $valeur): array
    {
        if (is_bool($valeur)) {
            return ['label' => $libelle, 'valeur' => $valeur ? 'Oui' : 'Non'];
        }

        $texte = DatesDonnees::francaise((string) $valeur);
        if (is_numeric($texte) && (FormatNombre::doitFormater($cle) || str_contains($libelle, '(GNF)'))) {
            $texte = FormatNombre::milliers($texte);
            if (str_contains($libelle, '(GNF)')) {
                return ['label' => trim(str_replace('(GNF)', '', $libelle)), 'valeur' => $texte . ' GNF'];
            }
        }

        return ['label' => $libelle, 'valeur' => $texte];
    }

    private function libelleDepuisCle(string $cle): string
    {
        $suffixe = str_contains($cle, '.') ? substr($cle, strpos($cle, '.') + 1) : $cle;

        return ucfirst(str_replace('_', ' ', $suffixe));
    }

    /**
     * Qui signe la fiche. Une vente engage deux parties : le vendeur et l'acquéreur signent chacun.
     *
     * Une signature recueillie à l'écran n'en porte qu'une. Elle va sous le nom de son signataire ;
     * s'il n'est ni vendeur ni acquéreur, elle garde une ligne à elle — jamais celle d'un autre.
     *
     * @return array<int, array{titre: string, nom: ?string, signature: ?array}>
     */
    private function signataires(Dossier $dossier, ?array $signature): array
    {
        if ($dossier->typeActe?->categorie !== CategorieActe::Vente) {
            return [['titre' => 'Signature du client', 'nom' => $signature['signataire'] ?? null, 'signature' => $signature]];
        }

        $lignes = [];
        foreach (['vendeur' => 'Signature du vendeur', 'acheteur' => "Signature de l'acquéreur"] as $role => $titre) {
            // Avec les personnes ajoutées du même côté (`co_vendeur`, `co_acheteur`).
            $noms = $dossier->parties->whereIn('role', [$role, "co_{$role}"])->sortByDesc(fn ($p) => $p->role === $role)->pluck('nom')->filter()->values()->all() ?: [null];
            // Une succession vend par son administrateur.
            if ($role === 'vendeur' && \App\Support\SuccessionVente::concerne($dossier->typeActe->code, $dossier->questionnaire?->donnees ?? [])) {
                $noms = \App\Support\SuccessionVente::vendeurs($dossier)->pluck('nom')->filter()->values()->all() ?: [null];
            }
            foreach ($noms as $nom) {
                $lignes[] = ['titre' => $titre, 'nom' => $nom, 'signature' => null];
            }
        }

        if ($signature) {
            $cle   = fn (?string $n) => Str::slug((string) $n);
            $place = collect($lignes)->search(fn (array $l) => $l['nom'] && $cle($l['nom']) === $cle($signature['signataire']));
            if ($place === false) {
                $lignes[] = ['titre' => 'Signature du client', 'nom' => $signature['signataire'], 'signature' => $signature];
            } else {
                $lignes[$place]['signature'] = $signature;
            }
        }

        return $lignes;
    }
}
