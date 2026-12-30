<?php

namespace App\Services;

use App\Enums\StatutFormalite;
use App\Models\Bareme;
use App\Models\Dossier;
use App\Models\Formalite;

/**
 * Génère automatiquement les formalités administratives d'un dossier à partir des
 * Bareme marqués `genere_formalite` pour son TypeActe, afin d'éviter la saisie
 * manuelle une par une des démarches déjà connues à l'avance.
 *
 * Un même Bareme sert donc à la fois à la facturation (FacturationService) et,
 * optionnellement, à la génération de la Formalite correspondante — les deux
 * mécanismes de calcul restent distincts (conventions de taux différentes,
 * voir Bareme::calculerMontant() vs Formalite::calculerMontant()).
 */
class FormaliteGenerationService
{
    public function genererFormalites(Dossier $dossier): void
    {
        $dossier->loadMissing('typeActe.baremes');

        // Même filtre conditionnel que la facturation (prédicat partagé
        // Bareme::estApplicableA) : une démarche « enregistrement DNSV » ne doit pas être
        // ouverte au formaliste sur un dossier qui n'augmente pas le capital.
        $baremes = $dossier->typeActe->baremes()->actif()->genereFormalite()->get()
            ->filter(fn (Bareme $bareme) => $bareme->estApplicableA($dossier))
            ->values();

        // Même assiette que la facture (FacturationService::assiette) — et non `dossier.valeur`,
        // que plus rien ne renseigne : la formalité au pourcentage partait sans montant.
        $assiette = app(FacturationService::class)->assiette($dossier);

        // Passe 1 : créer/mettre à jour chaque Formalite, indexée par bareme_id afin
        // de pouvoir résoudre les dépendances (bareme->depend_de_bareme_id) ensuite.
        $formaliteIdParBaremeId = [];

        foreach ($baremes as $bareme) {
            $montantBase = $bareme->base_calcul === 'montant_fixe'
                ? ($bareme->montant_fixe !== null ? (float) $bareme->montant_fixe : null)
                : $assiette;

            $formalite = Formalite::updateOrCreate(
                ['dossier_id' => $dossier->id, 'bareme_id' => $bareme->id],
                [
                    'organisme'      => $bareme->organismeFormalite(),
                    'libelle'        => $bareme->libelle,
                    'ordre'          => $bareme->ordre,
                    'statut'         => 'a_deposer',
                    // Bareme::taux est en pourcentage (0-100), Formalite::calculerMontant()
                    // attend une fraction (0-1) — conversion faite ici, jamais visible à l'admin.
                    'taux'           => $bareme->base_calcul === 'valeur_acte' && $bareme->taux !== null
                        ? $bareme->tauxPour($dossier) / 100
                        : null,
                    'montant_base'   => $montantBase,
                    'type_impot'     => $bareme->type_impot,
                    'retour_attendu' => $bareme->retour_attendu,
                    'delai_heures'   => $bareme->delai_heures,
                ]
            );

            if ($bareme->base_calcul === 'montant_fixe') {
                // Pas de taux à appliquer : le montant calculé est le montant fixe lui-même.
                $formalite->update(['montant_calcule' => $montantBase]);
            } elseif ($formalite->taux && $formalite->montant_base) {
                $formalite->calculerMontant();
            }

            if ($formalite->wasRecentlyCreated) {
                // ⚠️ **À la création seulement**, comme les pièces requises juste en dessous.
                // Dans le tableau d'attributs d'`updateOrCreate`, une régénération réécrirait
                // l'instantané — exactement ce que la copie est censée empêcher : un barème
                // modifié en cours de route changerait ce qu'un dossier déjà ouvert réclame au
                // retour. `genererFormalites()` n'est appelé que depuis `store()` aujourd'hui,
                // mais s'appuyer là-dessus, c'est laisser un piège armé.
                $formalite->update(['donnees_au_retour' => $bareme->donnees_au_retour]);

                foreach ([[$bareme->pieces_au_depot, true], [$bareme->pieces_requises, false]] as [$libelles, $auDepot]) {
                    foreach ($libelles ?? [] as $label) {
                        $formalite->pieces()->create([
                            'nom'        => $label,
                            'categorie'  => 'piece_justificative',
                            'est_requis' => true,
                            'est_fourni' => false,
                            'au_depot'   => $auDepot,
                        ]);
                    }
                }
            }

            $formaliteIdParBaremeId[$bareme->id] = $formalite->id;
        }

        // Passe 2 : résoudre les dépendances entre démarches du même dossier.
        foreach ($baremes as $bareme) {
            if (!$bareme->depend_de_bareme_id) {
                continue;
            }

            $formaliteId = $formaliteIdParBaremeId[$bareme->id] ?? null;
            $dependFormaliteId = $formaliteIdParBaremeId[$bareme->depend_de_bareme_id] ?? null;

            if ($formaliteId && $dependFormaliteId) {
                Formalite::whereKey($formaliteId)->update(['depend_de_formalite_id' => $dependFormaliteId]);
            }
        }

        $this->fixerEcheances($dossier);
    }

    /**
     * Pose l'échéance des démarches **à déposer** d'après la dernière signature de l'acte.
     *
     * Elles partaient de la création du dossier : un délai de 72 heures expirait pendant la rédaction,
     * et le formaliste voyait en retard des démarches que personne ne pouvait encore faire. Tant que
     * l'acte n'est pas signé par tous, il n'y a donc pas d'échéance — ni alerte.
     *
     * Rappelée à chaque date constatée ou corrigée. Ne touche ni une démarche déposée, dont
     * l'échéance court du dépôt (`FormaliteController::deposer()`), ni une démarche saisie à la main,
     * qui n'a pas de délai mais une date choisie.
     */
    public function fixerEcheances(Dossier $dossier): void
    {
        $signature = $dossier->derniereSignature();

        $dossier->formalites()->where('statut', StatutFormalite::ADeposer->value)
            ->whereNotNull('delai_heures')->whereNull('depose_at')->get()
            ->each(fn (Formalite $f) => $f->update([
                'echeance_at' => $signature?->copy()->addHours($f->delai_heures),
            ]));
    }
}
