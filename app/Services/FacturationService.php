<?php

namespace App\Services;

use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\LigneFacture;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Service de facturation automatique.
 *
 * Calcule et génère les lignes de facture d'un dossier en se basant
 * sur les barèmes paramétrés en base de données (table `baremes`).
 *
 * Principe :
 * - Chaque type d'acte possède N barèmes (taux % ou montant fixe).
 * - La "valeur de l'acte" (assiette) dépend de la catégorie :
 *     • Vente   → prix de vente
 *     • Bail    → total des loyers sur la durée
 *     • Société → capital social
 *     • Hypothèque → montant du crédit
 * - Cette assiette est passée en paramètre ou extraite du questionnaire.
 */
class FacturationService
{
    /**
     * Génère (ou regénère) la facture d'un dossier.
     *
     * @param Dossier    $dossier      Le dossier concerné
     * @param float|null $assiette     La valeur de base pour le calcul (prix, capital, loyers…)
     * @param string     $objet        L'objet de la facture
     * @return Facture   La facture créée avec ses lignes
     */
    public function genererFacture(Dossier $dossier, ?float $assiette = null, string $objet = ''): Facture
    {
        // La régénération supprime la facture existante (voir plus bas) — refusée dès
        // qu'un paiement a déjà été enregistré dessus, pour ne jamais perdre
        // l'historique des encaissements du dossier.
        // La **principale** seulement : une facture complémentaire (mécanisme abandonné le
        // 2026-12-17, aucune n'a jamais été établie) ne se régénère pas.
        if ($dossier->factures()->principales()->whereHas('paiements')->exists()) {
            throw ValidationException::withMessages([
                'facture' => ["Impossible de régénérer la facture : des paiements ont déjà été enregistrés sur ce dossier."],
            ]);
        }

        // Une facture **émise** porte un numéro légal : la supprimer pour la refaire laisserait un
        // trou dans la numérotation (retour R20, 2026-11-16). Seule une proforma se régénère.
        if ($dossier->factures()->principales()->where('statut', \App\Enums\StatutFacture::Emise)->exists()) {
            throw ValidationException::withMessages([
                'facture' => ["Impossible de régénérer la facture : elle a déjà été émise et numérotée."],
            ]);
        }

        // Essayer de déduire l'assiette du questionnaire si non fournie
        if ($assiette === null) {
            $assiette = $this->assiette($dossier);
        }

        // Récupérer les barèmes actifs pour ce type d'acte, en écartant ceux qui ne
        // concernent pas les modifications statutaires décidées par ce dossier (voir
        // Bareme::estApplicableA) — sans ce filtre, un transfert de siège se voyait
        // facturer une DNSV et une constitution l'enregistrement de statuts « mis à jour ».
        $baremes = Bareme::where('type_acte_id', $dossier->type_acte_id)
            ->where('actif', true)
            ->orderBy('ordre')
            ->get()
            ->filter(fn (Bareme $bareme) => $bareme->estApplicableA($dossier))
            ->values();

        if ($baremes->isEmpty()) {
            // Pas de barème configuré : on crée une facture vide
            return $this->creerFactureVide($dossier, $assiette, $objet);
        }

        return DB::transaction(function () use ($dossier, $baremes, $assiette, $objet) {
            // ⚠️ **Les remises survivent à la régénération.** Cette méthode supprime la facture
            // et la reconstruit ; sans cette reprise, une remise accordée à la main
            // disparaîtrait au premier recalcul, en silence — perte d'une décision commerciale.
            // Relevées par barème, puisque c'est la seule chose stable entre l'ancienne facture
            // et la nouvelle.
            $remisesAnterieures = $this->remisesParBareme($dossier);

            // ⚠️ **Les lignes saisies à la main survivent aussi.** Même raison que les remises :
            // quelqu'un les a voulues. Elles n'ont pas de barème — rien ne les recréerait — et
            // la suppression de la note les emporterait **en silence**. Le défaut n'existait
            // pas tant que la régénération n'était offerte nulle part ; le bouton « Recalculer »
            // du 2026-12-08 la met à portée de clic, et c'est ce qui rend la perte possible.
            $lignesManuelles = $this->lignesSaisiesALaMain($dossier, $assiette);

            // Une ligne facultative ne vient que si l'étude l'a ajoutée : alors, elle reste.
            $dejaLa  = LigneFacture::whereIn('facture_id', $dossier->factures()->principales()->pluck('id'))->pluck('bareme_id')->filter();
            $vente   = \App\Support\DocumentsVente::concerne($dossier->typeActe?->code);
            $baremes = $baremes->filter(fn (Bareme $b) => ! ($vente && $b->facultatif) || $dejaLa->contains($b->id));

            // Même raison pour l'en-tête saisi à la main : la banque choisie, le nombre de pages
            // (timbres, rôles) et l'expéditeur. Jusqu'au 2026-11-20, une régénération les effaçait
            // — les pages tapées sur les deux lignes repartaient à 0, en silence.
            $entete = $dossier->factures()->principales()->latest('id')->first()
                ?->only(['compte_bancaire_id', 'banque', 'compte_numero', 'nb_pages', 'expediteur']) ?? [];

            // Supprimer l'ancienne facture si elle existe (regénération)
            // La principale seule (une complémentaire, s'il en existait, ne se régénère pas).
            $dossier->factures()->principales()->delete();

            // Créer la facture
            $facture = Facture::create([
                ...$entete,
                'dossier_id'       => $dossier->id,
                // Proforma, sans numéro : il n'est attribué qu'à l'émission (R20).
                'statut'           => \App\Enums\StatutFacture::Proforma,
                'note_numero'      => null,
                'note_date'        => now(),
                'objet'            => $objet ?: $dossier->objet,
                'assiette_chiffres' => $assiette ?? 0,
                'total_chiffres'   => 0,
            ]);

            // Calculer et créer chaque ligne
            $total = 0;

            foreach ($baremes as $bareme) {
                // Le montant liquidé au retour d'une formalité prime sur le prix du barème
                // (droits d'enregistrement, 2026-12-17) — voir appliquerMontantDuRetour().
                $montant = $this->montantDuRetour($dossier, $bareme)
                    ?? $bareme->calculerMontant((float) ($assiette ?? 0), $bareme->tauxPour($dossier));

                /*
                 * ⚠️ **Aucune ligne n'est écartée parce qu'elle vaut zéro.**
                 *
                 * La garde d'origine sautait tout barème calculé à 0, sans un mot d'explication.
                 * Conséquence signalée par l'étude le 2026-12-08 : « Droits d'enregistrement des
                 * Statuts et de la DNSV » disparaissait **entièrement** de la note alors que sa
                 * formalité s'affichait, pièces et quittance comprises.
                 *
                 * Une première correction, le même jour, ne gardait la ligne que si le barème
                 * déclarait attendre son montant au retour (`donnees_au_retour`). Trop étroit :
                 * un barème **ajouté à la main** depuis Paramètres → Barèmes & Taux ne porte pas
                 * cette déclaration, et la ligne restait invisible. L'étude l'a reconstaté.
                 *
                 * La règle est donc générale, et c'est la bonne lecture de ce qu'elle demandait :
                 * un barème **actif** et applicable à ce dossier a été configuré exprès — il a sa
                 * ligne, fût-elle à zéro. Ce qui ne s'applique pas est déjà écarté plus haut
                 * (`actif`, `estApplicableA`), et c'est là que se décide une absence.
                 *
                 * Mesuré avant d'élargir : **33 lignes sur 34 dossiers** apparaîtraient à zéro, et
                 * ce sont toutes de vrais postes — droits d'enregistrement, publication au JAL,
                 * dépôt au greffe, enregistrement du procès-verbal. Environ une par dossier, aucun
                 * bruit. Ce qu'on en dit tient dans la mention portée par la ligne : « montant à
                 * confirmer » quand l'étude n'a pas de tarif, « montant connu au retour » quand
                 * les Impôts le liquideront.
                 */

                // Une ligne à la page prend les pages de la facture (timbres, rôles).
                $quantite = $bareme->par_page
                    ? (int) ($facture->nb_pages ?? 0)
                    : ($bareme->quantite_defaut ?? 1);

                $ligne = LigneFacture::create([
                    'facture_id'  => $facture->id,
                    // La ligne sait d'où elle vient : c'est ce qui permet de retrouver sa
                    // remise à la prochaine régénération, et de savoir si elle est remisable.
                    'bareme_id'   => $bareme->id,
                    ...$this->libelleEtTaux($dossier, $bareme, $assiette),
                    'quantite'    => $quantite,
                    'montant'     => $montant,
                    // Copié, pas relu : une facture émise garde la règle du jour où elle a été
                    // établie, même si le barème est reconfiguré ensuite.
                    'remise_autorisee' => (bool) $bareme->remise_autorisee,
                    // Honoraire ou débours, copié pour la même raison (comptabilité des dossiers).
                    'nature'           => $bareme->nature ?? \App\Enums\NatureLigne::pourOrganisme($bareme->organisme),
                    ...($remisesAnterieures[$bareme->id] ?? []),
                ]);

                $total += $ligne->total();
            }

            // Les lignes saisies à la main, replacées après celles des barèmes : aucun barème ne
            // les recréerait, et la suppression de la note les aurait emportées.
            foreach ($lignesManuelles as $manuelle) {
                $total += LigneFacture::create([...$manuelle, 'facture_id' => $facture->id])->total();
            }

            // Mettre à jour le total
            $facture->update(['total_chiffres' => round($total, 2)]);

            return $facture->load('lignes');
        });
    }

    /**
     * Ce que les barèmes demandent à ce dossier, avec les réponses du moment. À relever **avant** de
     * modifier le questionnaire, puis à confier à {@see suivreLeQuestionnaire()}.
     *
     * @return array{assiette: ?float, montants: array<int, float>} montants par barème
     */
    public function tarification(Dossier $dossier): array
    {
        $dossier  = $dossier->fresh(['questionnaire', 'typeActe']);
        $assiette = $this->assiette($dossier);

        return [
            'assiette' => $assiette,
            'montants' => Bareme::where('type_acte_id', $dossier->type_acte_id)->where('actif', true)->orderBy('ordre')->get()
                ->filter(fn (Bareme $b) => $b->estApplicableA($dossier))
                ->mapWithKeys(fn (Bareme $b) => [$b->id => (float) $b->calculerMontant((float) ($assiette ?? 0), $b->tauxPour($dossier))])
                ->all(),
        ];
    }

    /**
     * La proforma suit un changement du questionnaire (2026-12-30) : passer d'un transfert de siège à
     * une augmentation de capital laissait la note sans la ligne de la DNSV.
     *
     * Retouchée, et non refaite comme par « Recalculer » : seules bougent les lignes que ce changement
     * touche. Un montant corrigé à la main, une ligne retirée, une remise restent. Une note émise ou
     * déjà payée ne bouge pas, et on le dit.
     *
     * @param  array{assiette: ?float, montants: array<int, float>} $avant
     * @return string|null ce qu'il faut dire à l'écran
     */
    public function suivreLeQuestionnaire(Dossier $dossier, array $avant): ?string
    {
        $apres = $this->tarification($dossier);
        $note  = $dossier->factures()->principales()->latest('id')->first();
        if (! $note || $apres === $avant) {
            return null;
        }

        if (! $note->estProforma() || $note->paiements()->exists()) {
            return $apres['montants'] === $avant['montants'] ? null
                : "⚠ La note de frais n'a pas suivi ce changement : elle est émise ou déjà payée.";
        }

        $dossier = $dossier->fresh(['questionnaire', 'typeActe']);
        $vente   = \App\Support\DocumentsVente::concerne($dossier->typeActe?->code);
        $baremes = Bareme::whereKey(array_keys($apres['montants'] + $avant['montants']))->get()->keyBy('id');

        $change = DB::transaction(function () use ($note, $dossier, $vente, $baremes, $avant, $apres) {
            $change = false;
            $note->update(['assiette_chiffres' => $apres['assiette'] ?? 0]);

            foreach ($note->lignes()->get() as $ligne) {
                $id = $ligne->bareme_id;
                if ($id === null) {
                    // Une ligne ajoutée à la main au taux suit le prix, comme au recalcul.
                    if ($ligne->taux !== null && $apres['assiette'] !== $avant['assiette']) {
                        $ligne->update(['montant' => self::montantAuTaux($apres['assiette'], (float) $ligne->taux)]);
                        $change = true;
                    }
                } elseif (isset($avant['montants'][$id]) && ! isset($apres['montants'][$id])) {
                    $ligne->delete();
                    $change = true;
                } elseif (isset($avant['montants'][$id], $apres['montants'][$id])
                    && abs($avant['montants'][$id] - $apres['montants'][$id]) >= 0.01
                    && abs((float) $ligne->montant - $avant['montants'][$id]) < 0.01) {
                    $ligne->update([...$this->libelleEtTaux($dossier, $baremes[$id], $apres['assiette']), 'montant' => $apres['montants'][$id]]);
                    $change = true;
                }
            }

            foreach (array_diff_key($apres['montants'], $avant['montants']) as $id => $montant) {
                if (($vente && $baremes[$id]->facultatif) || $note->lignes()->where('bareme_id', $id)->exists()) {
                    continue;
                }
                $this->ajouterFacultative($note, $baremes[$id]);
                $change = true;
            }

            $note->recalculerTotal();

            return $change;
        });

        if (! $change) {
            return null;
        }
        \App\Models\JournalActivite::enregistrer($dossier, 'Note de frais proforma mise à jour après un changement du questionnaire', 'facturation', ['facture_id' => $note->id]);

        return 'La note de frais proforma a suivi.';
    }

    /**
     * Les lignes de la note principale que personne ne pourrait reconstruire : celles sans
     * barème, donc ajoutées à la main depuis l'écran du dossier.
     *
     * Rendues comme des attributs prêts à recréer, `facture_id` excepté — la note qui les
     * accueillera n'existe pas encore au moment où on les relève.
     *
     * @return list<array<string, mixed>>
     */
    private function lignesSaisiesALaMain(Dossier $dossier, ?float $assiette): array
    {
        return LigneFacture::query()
            ->whereIn('facture_id', $dossier->factures()->principales()->pluck('id'))
            ->whereNull('bareme_id')
            ->orderBy('ordre')
            ->get()
            ->map(fn (LigneFacture $l) => [
                'designation'      => $l->designation,
                'nature'           => $l->nature,
                'quantite'         => $l->quantite,
                'taux'             => $l->taux,
                // Une ligne au taux suit le prix, comme celles des barèmes.
                'montant'          => $l->taux !== null ? self::montantAuTaux($assiette, (float) $l->taux) : $l->montant,
                'remise_autorisee' => $l->remise_autorisee,
                'remise_type'      => $l->remise_type,
                'remise_valeur'    => $l->remise_valeur,
            ])
            ->all();
    }

    /**
     * Remises déjà accordées sur ce dossier, indexées par barème.
     *
     * Le rattachement se fait par `bareme_id` et non par désignation : celle-ci contient le
     * détail du calcul (« Honoraires (2 % de 50 000 000) »), qui change dès que l'assiette
     * bouge — or c'est précisément quand elle bouge qu'on régénère.
     *
     * ⚠️ Une remise **en montant** est reprise telle quelle et peut se retrouver supérieure à
     * la nouvelle ligne si le tarif a baissé. Elle n'est ni écrêtée ni effacée :
     * `TypeRemise::montantSurBrut()` la plafonne au calcul pour que le total ne devienne pas
     * négatif, et `LigneFacture::remiseDepasseLaLigne()` la signale à l'écran. Corriger tout
     * seul une décision commerciale serait pire que la montrer.
     *
     * @return array<int, array{remise_type: string, remise_valeur: float}>
     */
    private function remisesParBareme(Dossier $dossier): array
    {
        return LigneFacture::query()
            ->whereIn('facture_id', $dossier->factures()->principales()->pluck('id'))
            ->whereNotNull('bareme_id')
            ->whereNotNull('remise_type')
            ->get()
            ->mapWithKeys(fn (LigneFacture $l) => [$l->bareme_id => [
                'remise_type'   => $l->remise_type->value,
                'remise_valeur' => (float) $l->remise_valeur,
            ]])
            ->all();
    }

    /**
     * Simule la facturation (preview) sans rien persister.
     * Utile pour afficher un aperçu au client avant validation.
     *
     * ⚠️ Ne connaît qu'un `type_acte_id`, donc **aucun dossier** : elle ne peut pas appliquer
     * les barèmes conditionnés à un type de modification statutaire
     * ({@see Bareme::estApplicableA()}) et surestimera un dossier `SOC-MOD`. Sans appelant à
     * ce jour ; si elle en gagne un pour une modification, lui passer le Dossier.
     *
     * @return array{lignes: array, total: float, assiette: float}
     */
    public function simuler(int $typeActeId, float $assiette): array
    {
        $baremes = Bareme::where('type_acte_id', $typeActeId)
            ->where('actif', true)
            ->orderBy('ordre')
            ->get();

        $lignes = [];
        $total  = 0;

        foreach ($baremes as $bareme) {
            $montant = $bareme->calculerMontant($assiette);

            // Aucune ligne écartée parce qu'elle vaut zéro — **même règle que la note réelle**
            // (voir genererFacture). Elle y a été retirée le 2026-12-08 ; la laisser ici aurait
            // fait dire deux choses différentes au même barème, et la simulation aurait annoncé
            // une note plus courte que celle qu'on établit ensuite.
            $quantite = $bareme->quantite_defaut ?? 1;

            $lignes[] = [
                'organisme'   => $bareme->organisme,
                'libelle'     => $bareme->libelle,
                'designation' => $this->formaterDesignation($bareme, $assiette),
                'taux'        => $bareme->taux,
                'montant_fixe' => $bareme->montant_fixe,
                'base_calcul' => $bareme->base_calcul,
                'quantite'    => $quantite,
                'montant'     => $montant,
                'total'       => $montant * $quantite,
            ];

            $total += $montant * $quantite;
        }

        return [
            'lignes'   => $lignes,
            'total'    => $total,
            'assiette' => $assiette,
        ];
    }

    /**
     * L'assiette (valeur de base) d'un dossier, déduite de son questionnaire — **seule source**.
     *
     * Publique depuis le 2026-11-18 : les formalités au pourcentage lisaient `dossier.valeur`,
     * champ que le formulaire de création ne renseigne plus (7 dossiers sur 33 l'ont, tous
     * antérieurs). Une vente créée aujourd'hui aurait reçu ses droits d'enregistrement à 7,5 %
     * **sans montant**, pendant que la facture, elle, déduisait la bonne assiette.
     * `FormaliteGenerationService`, la fiche et la liste des dossiers passent désormais ici.
     *
     * ⚠️ Les clés de `questionnaires.donnees` sont **préfixées** (`soc.capital_chiffres`,
     * `bien.prix_vente_chiffres`…) : les noms nus cherchés à l'origine ne correspondaient à
     * aucun questionnaire réel, si bien qu'aucune assiette n'était jamais déduite et que
     * chaque barème au pourcentage retombait sur `$dossier->valeur` ou sur zéro. Les deux
     * formes sont interrogées, les préfixées d'abord — un import historique peut porter les
     * anciennes.
     */
    public function assiette(Dossier $dossier): ?float
    {
        $donnees = $dossier->questionnaire?->donnees ?? [];

        // Cession de parts sociales : l'assiette du droit de 2 % est la **valeur des parts
        // cédées**, jamais le capital social (règle 10 du CR de juillet 2026). Testée avant
        // tout le reste, sans quoi `soc.capital_chiffres` — présent au questionnaire de
        // modification puisque la fiche société l'y projette — l'emporterait et gonflerait le
        // droit dans des proportions considérables.
        if (isset($donnees['modif.valeur_parts_cedees']) && is_numeric($donnees['modif.valeur_parts_cedees'])) {
            return (float) $donnees['modif.valeur_parts_cedees'];
        }

        // Chercher dans les clés connues du questionnaire
        $champsAssiette = [
            'bien.prix_vente_chiffres', // Vente (avec et sans titre foncier)
            'soc.capital_chiffres',     // Société
            'bq.montant_credit_chiffres', // Hypothèque
            'prix',                    // Vente — forme historique non préfixée
            'prix_vente',              // Vente variante
            'capital_chiffres',        // Société
            'capital',                 // Société variante
            'montant_credit_chiffres', // Hypothèque
            'loyer_total',             // Bail
        ];

        foreach ($champsAssiette as $champ) {
            if (isset($donnees[$champ]) && is_numeric($donnees[$champ])) {
                return (float) $donnees[$champ];
            }
        }

        // Pour les baux, tenter de calculer loyer × durée. `bail.duree_chiffres` est la clé
        // réelle des trois questionnaires de bail ; `duree_bail` n'a jamais existé.
        $loyer = $donnees['bail.loyer_chiffres'] ?? $donnees['loyer_chiffres'] ?? null;
        $duree = $donnees['bail.duree_chiffres'] ?? $donnees['duree_bail'] ?? null;
        if (is_numeric($loyer) && is_numeric($duree)) {
            $loyer = (float) $loyer;
            $duree = (int)   $duree;
            if ($loyer > 0 && $duree > 0) {
                return $loyer * 12 * $duree; // total des loyers mensuels sur la durée
            }
        }

        // Repli historique : `dossier.valeur` n'est plus saisi nulle part (retiré de la création,
        // puis de la modale le 2026-11-18). Il ne sert qu'aux 7 dossiers anciens qui le portent.
        if ($dossier->valeur) {
            return (float) $dossier->valeur;
        }

        return null;
    }

    public static function montantAuTaux(?float $assiette, float $taux): float
    {
        return round((float) $assiette * $taux / 100, 2);
    }

    /**
     * Pour une vente, le taux est une donnée de la ligne : la note de l'étude écrit « Honoraires = 5% »
     * et le prix une seule fois, en tête. Les autres actes gardent leur désignation.
     *
     * @return array{designation: string, cle: ?string, taux: ?float}
     */
    private function libelleEtTaux(Dossier $dossier, Bareme $bareme, ?float $assiette): array
    {
        $vente = \App\Support\DocumentsVente::concerne($dossier->typeActe?->code);

        return [
            'designation' => $vente ? $bareme->libelle : $this->formaterDesignation($bareme, $assiette),
            'cle'         => $vente ? $bareme->cle : null,
            'taux'        => $vente && $bareme->base_calcul === 'valeur_acte' ? $bareme->tauxPour($dossier) : null,
        ];
    }

    /** Ajoute une ligne facultative de la grille (« Frais de mutation… ») à une note déjà faite. */
    public function ajouterFacultative(Facture $facture, Bareme $bareme): LigneFacture
    {
        $dossier  = $facture->dossier;
        $assiette = (float) $facture->assiette_chiffres;
        $ligne = LigneFacture::create([
            'facture_id'       => $facture->id,
            'bareme_id'        => $bareme->id,
            ...$this->libelleEtTaux($dossier, $bareme, $assiette),
            'quantite'         => $bareme->par_page ? (int) ($facture->nb_pages ?? 0) : ($bareme->quantite_defaut ?? 1),
            'montant'          => $bareme->calculerMontant($assiette, $bareme->tauxPour($dossier)),
            'remise_autorisee' => (bool) $bareme->remise_autorisee,
            'nature'           => $bareme->nature,
        ]);
        $facture->recalculerTotal();

        return $ligne;
    }

    /**
     * Formate la désignation d'une ligne de facture
     * en incluant le taux ou le montant fixe pour plus de clarté.
     */
    private function formaterDesignation(Bareme $bareme, ?float $assiette): string
    {
        if ($bareme->base_calcul === 'montant_fixe') {
            return $bareme->libelle;
        }

        $tauxStr = rtrim(rtrim(number_format((float) $bareme->taux, 4, ',', ''), '0'), ',');

        if ($assiette && $assiette > 0) {
            // Imprimée dans la désignation de la ligne, donc sur la facture : « . » (R13).
            $assietteFormatee = \App\Support\FormatNombre::milliers(round($assiette));
            return "{$bareme->libelle} ({$tauxStr}% de {$assietteFormatee} GNF)";
        }

        return "{$bareme->libelle} ({$tauxStr}%)";
    }

    /**
     * Crée une facture vide (pas de barème trouvé, mais on trace l'existence).
     */
    private function creerFactureVide(Dossier $dossier, ?float $assiette, string $objet): Facture
    {
        return Facture::create([
            'dossier_id'        => $dossier->id,
            'statut'            => \App\Enums\StatutFacture::Proforma,
            'note_numero'       => null, // attribué à l'émission (R20)
            'note_date'         => now(),
            'objet'             => $objet ?: $dossier->objet,
            'assiette_chiffres' => $assiette ?? 0,
            'total_chiffres'    => 0,
        ]);
    }

    /**
     * Le montant saisi au retour d'une formalité remplace celui de **sa** ligne sur la note du
     * dossier (choix de l'étude, 2026-12-17).
     *
     * Les droits d'enregistrement des statuts et de la DNSV ne sont connus qu'au retour des Impôts.
     * Le barème porte le prix par défaut (0) ; le montant liquidé, saisi au retour, s'y substitue.
     * La ligne se comporte comme toutes les autres : pas de facture à part. Le 2026-11-23, la
     * réponse de l'étude (« connu au retour, 0 par défaut ») avait été lue comme une facture
     * complémentaire, ce qu'elle n'avait jamais demandé.
     *
     * Même règle que la modification d'une ligne à la main (`FactureController::
     * assertLignesModifiables`) : une note **émise** se met à jour tant qu'aucun paiement n'y est
     * enregistré ; au-delà, rien ne bouge sous les encaissements — et l'appelant le dit.
     *
     * @return array{etat: 'sans_note'|'sans_ligne'|'inchangee'|'mise_a_jour'|'paiements', facture: ?Facture, avant: ?float}
     */
    public function appliquerMontantDuRetour(\App\Models\Formalite $formalite, float $montant): array
    {
        return DB::transaction(function () use ($formalite, $montant) {
            $facture = $formalite->dossier->factures()->principales()->latest('id')->lockForUpdate()->first();

            if (! $facture) {
                // La note n'existe pas encore : sa génération reprendra ce montant
                // (`montantDuRetour()`).
                return ['etat' => 'sans_note', 'facture' => null, 'avant' => null];
            }

            $ligne = $facture->lignes()->where('bareme_id', $formalite->bareme_id)->first();

            if (! $ligne) {
                return ['etat' => 'sans_ligne', 'facture' => $facture, 'avant' => null];
            }

            $avant = (float) $ligne->montant;

            if (abs($avant - $montant) < 0.01) {
                return ['etat' => 'inchangee', 'facture' => $facture, 'avant' => $avant];
            }

            if ($facture->paiements()->exists()) {
                return ['etat' => 'paiements', 'facture' => $facture, 'avant' => $avant];
            }

            $ligne->update(['montant' => $montant]);
            $facture->recalculerTotal();

            return ['etat' => 'mise_a_jour', 'facture' => $facture->fresh('lignes'), 'avant' => $avant];
        });
    }

    /**
     * Le montant saisi au retour de la formalité de ce barème, s'il y en a un — il prime sur le
     * prix du barème quand la note est (re)calculée, sans quoi un recalcul de la proforma
     * effacerait les droits liquidés par les Impôts.
     */
    private function montantDuRetour(Dossier $dossier, Bareme $bareme): ?float
    {
        $valeur = \App\Models\Formalite::where('dossier_id', $dossier->id)
            ->where('bareme_id', $bareme->id)
            ->get()
            ->map(fn ($f) => $f->donnees_recues[\App\Enums\DonneeAuRetour::MontantDroits->value] ?? null)
            ->first(fn ($v) => is_numeric($v));

        return $valeur !== null ? (float) $valeur : null;
    }
}
