<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les statuts quittent `acte_principal` pour leur propre type.
 *
 * Demandé par l'étude le 2026-12-08 : « je vois qu'on ne l'a pas — on a DNSV, on a RCCM, mais il
 * n'y a pas de type document statut ». Sans lui, les statuts partagent `acte_principal` avec un
 * acte de vente, un bail, une procuration et un procès-verbal de dissolution : on ne peut pas
 * désigner « le statut » sans désigner tout le reste. Or c'est exactement ce qu'exige le comptage
 * des pages timbrées, qui additionne les pages des statuts et celles de la DNSV.
 *
 * Trois endroits portent ce vocabulaire, et les trois doivent suivre ensemble :
 *   - `modeles_actes.type_document`  — le rôle principal du gabarit ;
 *   - `modele_acte_roles`            — ses rôles, quand il en remplit plusieurs ;
 *   - `document_fichiers.categorie`  — ce que le document produit a recopié.
 *
 * ⚠️ **Appariement par le nom, et portée étroite.** Aucune colonne ne relie un document à son
 * gabarit, et `acte_principal` ne dit pas s'il s'agit de statuts. Mesuré le 2026-12-08 : les
 * gabarits concernés sont les **6** dont le nom commence par « Statuts » (SARLU, SARL, SAS, SASU,
 * SA, SNC) ; les autres `acte_principal` sont des PV, des procurations et des ventes, qui ne
 * doivent pas bouger. « Statuts mis à jour » porte déjà `statuts_maj` et reste où il est.
 *
 * ⚠️ **Rien ne casse si la migration ne tourne pas** : `Societe` cherche désormais les statuts
 * de constitution sous `statuts` **ou** `acte_principal`, et le comptage des pages s'abstient
 * plutôt que de deviner. Celle-ci range, elle ne répare pas une panne.
 *
 * Idempotente : elle ne touche que ce qui porte encore `acte_principal`.
 */
return new class extends Migration
{
    private const AVANT = 'acte_principal';
    private const APRES = 'statuts';

    public function up(): void
    {
        $gabarits = DB::table('modeles_actes')
            ->where('nom', 'like', 'Statuts%')
            ->where('type_document', self::AVANT)
            ->pluck('id');

        if ($gabarits->isEmpty()) {
            return;
        }

        DB::table('modeles_actes')->whereIn('id', $gabarits)
            ->update(['type_document' => self::APRES]);

        // Les rôles déclarés à part : un gabarit de statuts qui servait `acte_principal` sert
        // maintenant `statuts`. Ses autres rôles — `statuts_maj` pour une modification — ne sont
        // pas touchés.
        if (DB::getSchemaBuilder()->hasTable('modele_acte_roles')) {
            DB::table('modele_acte_roles')
                ->whereIn('modele_acte_id', $gabarits)
                ->where('type_document', self::AVANT)
                ->update(['type_document' => self::APRES]);
        }

        // Les documents déjà produits : leur catégorie a été recopiée du gabarit au moment de la
        // génération, et rien ne la relit. Sans cela, les dossiers existants resteraient hors du
        // comptage des pages.
        DB::table('document_fichiers')
            ->where('nom', 'like', 'Statuts%')
            ->where('categorie', self::AVANT)
            ->update(['categorie' => self::APRES]);
    }

    public function down(): void
    {
        // Pas de retour en arrière : rendre `acte_principal` aux statuts les confondrait de
        // nouveau avec les ventes et les procès-verbaux, ce que cette migration existe pour
        // défaire. Le vocabulaire, lui, garde `acte_principal` pour ceux-là.
    }
};
