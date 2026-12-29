<?php

namespace App\Support;

use App\Enums\NatureLigne;
use App\Models\Bareme;
use App\Models\TypeActe;
use Illuminate\Support\Collection;

/**
 * Les lignes que l'étude propose sur la note de frais d'une vente (module Vente, lot 6).
 *
 * Ce sont des valeurs de **départ** : une fois posées, elles se règlent dans Paramètres → Barèmes &
 * Taux, et {@see poser()} ne les reprend plus. Chaque ligne porte une `cle` : elle survit à un
 * changement de libellé, et dit quelle ligne du fichier Excel de l'étude lui prête sa mise en forme.
 */
final class GrilleVente
{
    public const SOURCE = "Module Vente de l'étude, 2026-12-28";

    /** Laissé par `down()` sur une ligne qu'il éteint : la seule que `poser()` rallume. */
    public const RETIREE = 'Éteinte au retrait de la note des ventes.';

    /** Taux réduit de l'article 534 du CGI, que commande le choix fait dans « Fiscalité ». */
    public const TAUX_NORMAL = 5;
    public const TAUX_REDUIT = 2;

    /**
     * `anciens` : le libellé sous lequel la ligne existait avant ce lot.
     *
     * « Frais acte de consentement » est rangé en débours, comme toute ligne dont on ignore si elle
     * rémunère l'étude (`Facture::totalParNature`) : à confirmer, réglable au barème.
     */
    private const IMMEUBLE = [
        'honoraires'     => ['Notaire', 'Honoraires', ['taux' => 5], 'anciens' => ['Honoraires du notaire']],
        'enregistrement' => ['Impots', "Droits d'enregistrement", ['taux' => self::TAUX_NORMAL, 'taux_reduit' => self::TAUX_REDUIT]],
        'virement'       => ['Conservation', 'Frais de virement', ['montant_fixe' => 500_000]],
        'enquete'        => ['Autre', "Frais d'enquête", ['montant_fixe' => 2_500_000]],
        'timbres'        => ['Impots', 'Timbres Fiscaux', ['montant_fixe' => 2_000, 'par_page' => true], 'anciens' => ['Timbres fiscaux']],
        'consentement'   => ['Autre', 'Frais acte de consentement', ['montant_fixe' => 1_000_000]],
        'roles'          => ['Impots', 'Rôles', ['montant_fixe' => 5_000, 'par_page' => true]],
        'debours'        => ['Autre', 'Débours', ['montant_fixe' => 2_000_000]],
    ];

    /** Les lignes que la grille remplace, ou qui ne concernent pas une vente d'immeuble. */
    private const REMPLACEES = ['Timbres fiscaux & rôles', 'Enregistrement APIP'];

    private const MOTIF_CORRECTION = "Désactivé le 2026-12-29 : doublon des timbres et rôles à la page, ou démarche étrangère à une vente d'immeuble.";

    private const MEUBLES = ['honoraires', 'enregistrement', 'timbres', 'roles'];

    /** @return Collection<int, string> id => code */
    public static function typesActes(): Collection
    {
        return TypeActe::whereIn('code', DocumentsVente::TYPES_ACTES)->pluck('code', 'id');
    }

    /** Pose ce qui manque. Un barème qui a déjà sa clé n'est jamais repris : l'étude a pu le régler. */
    public static function poser(): void
    {
        foreach (self::typesActes() as $typeActeId => $code) {
            $meubles = $code === 'VTE-MEU';
            $rang = 0;
            foreach ($meubles ? array_intersect_key(self::IMMEUBLE, array_flip(self::MEUBLES)) : self::IMMEUBLE as $cle => $ligne) {
                self::ligne($typeActeId, $cle, $ligne, ++$rang, $meubles);
            }
            if (! $meubles) {
                self::horsNote($typeActeId, $code);
            }
        }
    }

    private static function ligne(int $typeActeId, string $cle, array $ligne, int $rang, bool $meubles): void
    {
        [$organisme, $libelle, $montants] = $ligne;
        $existants = Bareme::where('type_acte_id', $typeActeId);
        if ((clone $existants)->where('cle', $cle)->exists()) {
            return;
        }
        $bareme = (clone $existants)->whereIn('libelle', [$libelle, ...($ligne['anciens'] ?? [])])->orderByDesc('actif')->first();

        if ($bareme) {
            $changements = ['cle' => $cle, 'libelle' => $libelle, 'ordre' => $rang];
            if ($cle === 'enregistrement' && ! $meubles) {
                // Le site appliquait 2 % dans tous les cas : c'est le taux réduit. Un autre taux a été
                // réglé par l'étude : il reste, et c'est à elle de le revoir.
                $changements['taux_reduit'] = self::TAUX_REDUIT;
                if ((float) $bareme->taux === (float) self::TAUX_REDUIT) {
                    $changements += ['taux' => self::TAUX_NORMAL, 'description' => self::descriptionDroits(), 'source' => self::SOURCE];
                }
            }
            // Une ligne éteinte par l'étude le reste.
            if ($bareme->source === self::RETIREE) {
                $changements += ['actif' => true, 'source' => self::SOURCE];
            }
            $bareme->update($changements);

            return;
        }

        $fixe = isset($montants['montant_fixe']);
        Bareme::create($montants + [
            'type_acte_id'     => $typeActeId,
            'cle'              => $cle,
            'organisme'        => $organisme,
            'nature'           => $cle === 'honoraires' ? NatureLigne::Honoraire : NatureLigne::Debours,
            'libelle'          => $libelle,
            'base_calcul'      => $fixe ? 'montant_fixe' : 'valeur_acte',
            'quantite_defaut'  => ($montants['par_page'] ?? false) ? 0 : 1,
            'remise_autorisee' => $cle === 'honoraires',
            'description'      => $cle === 'enregistrement' ? self::descriptionDroits() : null,
            'source'           => self::SOURCE,
            'actif'            => true,
            'ordre'            => $rang,
        ]);
    }

    /**
     * La mutation foncière d'un immeuble titré devient une ligne **facultative** : l'étude l'ajoute si
     * elle le veut, et la démarche reste ouverte dans les formalités. La plus-value reste éteinte ; sa
     * clé donne le taux du calcul indicatif.
     */
    private static function horsNote(int $typeActeId, string $code): void
    {
        $sansCle = fn (string $libelle) => Bareme::where('type_acte_id', $typeActeId)->whereNull('cle')->where('libelle', $libelle)->first();

        if ($code === 'VTE-IMM') {
            $sansCle('Frais de mutation Conservation Foncière')?->update(['cle' => 'mutation', 'facultatif' => true, 'ordre' => 9]);
        }
        $sansCle('Taxe sur plus-value immobilière')?->update(['cle' => 'plus_value', 'ordre' => 10]);
    }

    /**
     * Retire de la note ce que la grille a remplacé (corrections du 2026-12-29).
     *
     * `poser()` a ajouté « Timbres Fiscaux » et « Rôles » à la page **à côté** de l'ancien forfait
     * « Timbres fiscaux & rôles », resté actif sur le site : le client payait les deux. L'APIP
     * n'intervient pas dans une vente d'immeuble, ni sur la note ni comme démarche. Et sans titre
     * foncier il n'y a rien à muter d'office : la ligne reste proposée (à confirmer par l'étude).
     *
     * Éteint, jamais supprimé ; aucune facture ni formalité déjà créée n'est touchée.
     *
     * @return array<int, array<string, mixed>> l'état d'avant, par barème, pour revenir en arrière
     */
    public static function corriger(): array
    {
        $avant = [];
        $changer = function (?Bareme $bareme, array $valeurs) use (&$avant) {
            if (! $bareme) {
                return;
            }
            $bareme->fill($valeurs);
            if ($bareme->isDirty()) {
                $avant[$bareme->id] = array_intersect_key($bareme->getRawOriginal(), $valeurs);
                $bareme->save();
            }
        };

        foreach (self::typesActes() as $typeActeId => $code) {
            $duType = fn () => Bareme::where('type_acte_id', $typeActeId);
            foreach (['timbres', 'roles'] as $cle) {
                $changer($duType()->where('cle', $cle)->first(), ['par_page' => true, 'quantite_defaut' => 0]);
            }
            if ($code === 'VTE-MEU') {
                continue;
            }
            foreach ($duType()->whereNull('cle')->whereIn('libelle', self::REMPLACEES)->where('actif', true)->get() as $bareme) {
                $changer($bareme, ['actif' => false, 'source' => self::MOTIF_CORRECTION]);
            }
            if ($code === 'VTE-SAN') {
                $changer($duType()->where('libelle', 'Frais de mutation Conservation Foncière')->first(), [
                    'cle' => 'mutation', 'facultatif' => true, 'actif' => true, 'genere_formalite' => false, 'ordre' => 9,
                ]);
            }
        }

        return $avant;
    }

    private static function descriptionDroits(): string
    {
        return "Taux normal ; le taux réduit vaut pour les cas de faveur de l'article 534 du CGI.";
    }
}
