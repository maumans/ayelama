<?php

namespace Database\Seeders;

use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Seed les modèles d'actes en copiant les fichiers depuis Documents reçus/.
 *
 * Règle :
 *   - source .docx existante → copie vers storage/local, est_actif = true
 *   - source .doc  ou introuvable → pas de copie, est_actif = false (à convertir)
 *   - source .xls  → ignoré (factures Excel gérées séparément)
 */
class ModeleActeSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::withRole('administrateur')->first();
        $types = TypeActe::pluck('id', 'code');

        // Répertoire source — relatif à la racine du projet
        $srcBase = base_path('Documents reçus');

        // ──────────────────────────────────────────────────────────────────────
        // Mapping : source → destination + métadonnées ModeleActe
        //   'src'  : chemin relatif à $srcBase (séparateur /)
        //   'dest' : chemin dans Storage::disk('local') (= modeles/...)
        // ──────────────────────────────────────────────────────────────────────
        $mappings = [

            // ════════════════════════════════════════════════════════════════
            // SUCCURSALE (SOC-SUC) — les cinq actes de l'étude, 2026-12-24 (décision #202)
            //
            // Balisés sur `docs/ACTES/SUCCURSALE/`. Le PV n'est un acte que si l'étude le rédige
            // (`VarianteSuccursale`). La **déclaration sur l'honneur** a été retirée à la demande de
            // l'étude : ses dossiers n'en comportent pas. Le RCCM change de fichier : l'ancien
            // plaçait la société mère sous DENOMINATION, l'étude y met la succursale.
            // Mêmes lignes dans la migration `2026_12_24_160000_…` — `InstallationSuccursaleTest`.
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SUC', 'type_document' => 'pv_succursale', 'version' => '1.0', 'variante' => 'pv_etude',
                'nom'  => "PV d'ouverture de succursale",
                'src'  => 'Modèles succursale 2026-12-24/pv-succursale.docx',
                'dest' => 'modeles/societe/pv-succursale.docx',
            ],
            [
                'code' => 'SOC-SUC', 'type_document' => 'depot_actes', 'version' => '1.0',
                'nom'  => 'Acte de dépôt Succursale',
                'src'  => 'Modèles succursale 2026-12-24/depot-actes-succursale.docx',
                'dest' => 'modeles/societe/depot-actes-succursale.docx',
            ],
            [
                'code' => 'SOC-SUC', 'type_document' => 'page_garde', 'version' => '1.0',
                'nom'  => 'Page de garde Succursale',
                'src'  => 'Modèles succursale 2026-12-24/page-garde-succursale.docx',
                'dest' => 'modeles/societe/page-garde-succursale.docx',
            ],
            [
                'code' => 'SOC-SUC', 'type_document' => 'rccm', 'version' => '2.0',
                'nom'  => 'RCCM Succursale',
                'src'  => 'Modèles succursale 2026-12-24/rccm-succursale.docx',
                'dest' => 'modeles/societe/rccm-succursale-2026-12.docx',
            ],
            [
                'code' => 'SOC-SUC', 'type_document' => 'insertion', 'version' => '1.0',
                'nom'  => 'Insertion au JORG Succursale',
                'src'  => 'Modèles succursale 2026-12-24/insertion-succursale.docx',
                'dest' => 'modeles/societe/insertion-succursale.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SARLU
            //
            // ⚠️ **Pas de page de garde de constitution**, pour aucune forme (SARLU, SARL, SAS,
            // SASU, SA). L'étude les a supprimées de l'écran Modèles le 2026-12-02, et l'a
            // confirmé le 2026-12-10 : c'est voulu. Les semer encore les aurait recréées au
            // prochain `db:seed` (`firstOrCreate` par nom), contre sa décision. Les fichiers
            // balisés restent dans `Documents reçus/Modèles finaux 2026-11/` — les rétablir est
            // une ligne par forme. Les pages de garde de modification et de vente ne sont pas
            // concernées.
            //
            // Version 2.1 (2026-12-10) pour les 24 actes SARLU, SARL, SAS et SASU : rebalisés pour
            // être fidèles, dans leur mise en forme, aux actes de l'étude — `tools/fidelite/`,
            // `FideliteGabaritsSocieteTest`, migration `2026_12_10_150000_…`.
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SARLU', 'type_document' => 'statuts', 'version' => '2.2',
                'nom'  => 'Statuts SARLU',
                'src'  => 'Modèles finaux 2026-11/SARLU/statuts-sarlu.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/statuts-sarlu.docx',
            ],
            [
                'code' => 'SOC-SARLU', 'type_document' => 'attestation', 'version' => '2.1',
                'nom'  => 'Attestation de dépôt du capital SARLU',
                'src'  => 'Modèles finaux 2026-11/SARLU/attestation-capital-sarlu.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/attestation-capital-sarlu.docx',
            ],
            [
                'code' => 'SOC-SARLU', 'type_document' => 'declaration', 'version' => '2.1',
                'nom'  => "Déclaration sur l'honneur SARLU",
                'src'  => 'Modèles finaux 2026-11/SARLU/declaration-honneur-sarlu.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/declaration-honneur-sarlu.docx',
            ],
            [
                'code' => 'SOC-SARLU', 'type_document' => 'dnsv', 'version' => '2.2',
                'nom'  => 'DNSV SARLU',
                'src'  => 'Modèles finaux 2026-11/SARLU/dnsv-sarlu.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/dnsv-sarlu.docx',
            ],
            [
                'code' => 'SOC-SARLU', 'type_document' => 'insertion', 'version' => '2.1',
                'nom'  => 'Insertion au JORG SARLU',
                'src'  => 'Modèles finaux 2026-11/SARLU/insertion-sarlu.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/insertion-sarlu.docx',
            ],
            [
                'code' => 'SOC-SARLU', 'type_document' => 'rccm', 'version' => '2.2',
                'nom'  => 'RCCM SARLU',
                'src'  => 'Modèles finaux 2026-11/SARLU/rccm-sarlu.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/rccm-sarlu.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SARL
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SARL', 'type_document' => 'statuts', 'version' => '2.2',
                'nom'  => 'Statuts de SARL',
                'src'  => 'Modèles finaux 2026-11/SARL/statuts-sarl.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/statuts-sarl.docx',
            ],
            [
                'code' => 'SOC-SARL', 'type_document' => 'attestation', 'version' => '2.1',
                'nom'  => 'Attestation de dépôt du capital SARL',
                'src'  => 'Modèles finaux 2026-11/SARL/attestation-capital-sarl.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/attestation-capital-sarl.docx',
            ],
            [
                'code' => 'SOC-SARL', 'type_document' => 'declaration', 'version' => '2.1',
                'nom'  => "Déclaration sur l'honneur SARL",
                'src'  => 'Modèles finaux 2026-11/SARL/declaration-honneur-sarl.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/declaration-honneur-sarl.docx',
            ],
            [
                'code' => 'SOC-SARL', 'type_document' => 'dnsv', 'version' => '2.2',
                'nom'  => 'DNSV SARL',
                'src'  => 'Modèles finaux 2026-11/SARL/dnsv-sarl.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/dnsv-sarl.docx',
            ],
            [
                'code' => 'SOC-SARL', 'type_document' => 'insertion', 'version' => '2.1',
                'nom'  => 'Insertion au JORG SARL',
                'src'  => 'Modèles finaux 2026-11/SARL/insertion-sarl.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/insertion-sarl.docx',
            ],
            [
                'code' => 'SOC-SARL', 'type_document' => 'rccm', 'version' => '2.2',
                'nom'  => 'RCCM SARL',
                'src'  => 'Modèles finaux 2026-11/SARL/rccm-sarl.docx', // modèles finaux de l'étude, 2026-11-20
                'dest' => 'modeles/societe/rccm-sarl.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SAS
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SAS', 'type_document' => 'statuts', 'version' => '2.3', // durée du mandat en gras, #176
                'nom'  => 'Statuts SAS',
                'src'  => 'Modèles finaux 2026-12/SAS/statuts-sas.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/statuts-sas.docx',
            ],
            [
                'code' => 'SOC-SAS', 'type_document' => 'attestation', 'version' => '2.1',
                'nom'  => 'Attestation de dépôt du capital SAS',
                'src'  => 'Modèles finaux 2026-12/SAS/attestation-capital-sas.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/attestation-capital-sas.docx',
            ],
            [
                'code' => 'SOC-SAS', 'type_document' => 'declaration', 'version' => '2.1',
                'nom'  => "Déclaration sur l'honneur SAS",
                'src'  => 'Modèles finaux 2026-12/SAS/declaration-honneur-sas.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/declaration-honneur-sas.docx',
            ],
            [
                'code' => 'SOC-SAS', 'type_document' => 'dnsv', 'version' => '2.2',
                'nom'  => 'DNSV SAS',
                'src'  => 'Modèles finaux 2026-12/SAS/dnsv-sas.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/dnsv-sas.docx',
            ],
            [
                'code' => 'SOC-SAS', 'type_document' => 'insertion', 'version' => '2.1',
                'nom'  => 'Insertion au JORG SAS',
                'src'  => 'Modèles finaux 2026-12/SAS/insertion-sas.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/insertion-sas.docx',
            ],
            [
                'code' => 'SOC-SAS', 'type_document' => 'rccm', 'version' => '2.2',
                'nom'  => 'RCCM SAS',
                'src'  => 'Modèles finaux 2026-12/SAS/rccm-sas.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/rccm-sas.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SASU
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SASU', 'type_document' => 'statuts', 'version' => '2.2',
                'nom'  => 'Statuts SASU',
                'src'  => 'Modèles finaux 2026-12/SASU/statuts-sasu.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/statuts-sasu.docx',
            ],
            [
                'code' => 'SOC-SASU', 'type_document' => 'attestation', 'version' => '2.1',
                'nom'  => 'Attestation de dépôt du capital SASU',
                'src'  => 'Modèles finaux 2026-12/SASU/attestation-capital-sasu.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/attestation-capital-sasu.docx',
            ],
            [
                'code' => 'SOC-SASU', 'type_document' => 'declaration', 'version' => '2.1',
                'nom'  => "Déclaration sur l'honneur SASU",
                'src'  => 'Modèles finaux 2026-12/SASU/declaration-honneur-sasu.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/declaration-honneur-sasu.docx',
            ],
            [
                'code' => 'SOC-SASU', 'type_document' => 'dnsv', 'version' => '2.2',
                'nom'  => 'DNSV SASU',
                'src'  => 'Modèles finaux 2026-12/SASU/dnsv-sasu.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/dnsv-sasu.docx',
            ],
            [
                'code' => 'SOC-SASU', 'type_document' => 'insertion', 'version' => '2.1',
                'nom'  => 'Insertion au JORG SASU',
                'src'  => 'Modèles finaux 2026-12/SASU/insertion-sasu.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/insertion-sasu.docx',
            ],
            [
                'code' => 'SOC-SASU', 'type_document' => 'rccm', 'version' => '2.2',
                'nom'  => 'RCCM SASU',
                'src'  => 'Modèles finaux 2026-12/SASU/rccm-sasu.docx', // dossier final de l'étude, balisé le 2026-12-10
                'dest' => 'modeles/societe/rccm-sasu.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SA — dossier final PETROSIM, balisé le 2026-12-11 (plan `docs/kit-modeles/10`,
            // session 3, décision #178). Six actes principaux : la liste des souscripteurs et le
            // RCCM Mo Bis sont propres à la SA. Les noms existants sont gardés (« Statuts de SA »),
            // la régénération d'un acte retrouvant son gabarit par le nom.
            //
            // ⚠️ La déclaration sur l'honneur reste un marque-place : le dossier fourni n'en a pas
            // (question 7 du plan 10). L'attestation, marque-place jusqu'au 2026-12-18, est
            // désormais celle de la SAS adaptée — voir plus bas.
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SA', 'type_document' => 'statuts', 'version' => '2.1',
                'nom'  => 'Statuts de SA',
                'src'  => 'Modèles finaux 2026-12/SA/statuts-sa.docx',
                'dest' => 'modeles/societe/statuts-sa.docx',
            ],
            // Attestation : celle de la SAS, forme seule changée (2026-12-18, décision #186) — elle
            // atteste une libération **totale**, fausse pour une SA libérée en partie (question 7).
            [
                'code' => 'SOC-SA', 'type_document' => 'attestation', 'version' => '2.0',
                'nom'  => 'Attestation de dépôt du capital SA',
                'src'  => 'Modèles finaux 2026-12/SA/attestation-capital-sa.docx',
                'dest' => 'modeles/societe/attestation-capital-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'declaration', 'version' => '1.0',
                'nom'  => "Déclaration sur l'honneur SA",
                'src'  => null,
                'dest' => 'modeles/societe/declaration-honneur-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'dnsv', 'version' => '2.1',
                'nom'  => 'DNSV SA',
                'src'  => 'Modèles finaux 2026-12/SA/dnsv-sa.docx',
                'dest' => 'modeles/societe/dnsv-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'liste_souscripteurs', 'version' => '2.0',
                'nom'  => 'Liste des souscripteurs SA',
                'src'  => 'Modèles finaux 2026-12/SA/liste-souscripteurs-sa.docx',
                'dest' => 'modeles/societe/liste-souscripteurs-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'insertion', 'version' => '2.0',
                'nom'  => 'Insertion au JORG SA',
                'src'  => 'Modèles finaux 2026-12/SA/insertion-sa.docx',
                'dest' => 'modeles/societe/insertion-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'rccm', 'version' => '2.2',
                'nom'  => 'RCCM SA',
                'src'  => 'Modèles finaux 2026-12/SA/rccm-sa.docx',
                'dest' => 'modeles/societe/rccm-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'rccm', 'version' => '2.1',
                'nom'  => 'RCCM Mo Bis SA',
                'src'  => 'Modèles finaux 2026-12/SA/rccm-bis-sa.docx',
                'dest' => 'modeles/societe/rccm-bis-sa.docx',
            ],
            // Actes secondaires SA (2026-12-18, décision #186) — non timbrés. Le bulletin met le
            // document entier dans `${actionnaires_morales}` : un bulletin par société souscriptrice.
            [
                // 2.1 : un bulletin par personne physique aussi (2026-12-21, décision #189).
                'code' => 'SOC-SA', 'type_document' => 'bulletin', 'version' => '2.1',
                'nom'  => 'Bulletin de souscription SA',
                'src'  => 'Modèles finaux 2026-12/SA/bulletin-sa.docx',
                'dest' => 'modeles/societe/bulletin-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'feuille_presence', 'version' => '2.0',
                'nom'  => "Feuille de présence de l'AG constitutive SA",
                'src'  => 'Modèles finaux 2026-12/SA/feuille-presence-ag-sa.docx',
                'dest' => 'modeles/societe/feuille-presence-ag-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'feuille_presence', 'version' => '2.1',
                'nom'  => 'Feuille de présence du CA SA',
                'src'  => 'Modèles finaux 2026-12/SA/feuille-presence-ca-sa.docx',
                'dest' => 'modeles/societe/feuille-presence-ca-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'pv_constitutif', 'version' => '2.1',
                'nom'  => "PV de l'AG constitutive SA",
                'src'  => 'Modèles finaux 2026-12/SA/pv-ag-sa.docx',
                'dest' => 'modeles/societe/pv-ag-sa.docx',
            ],
            [
                'code' => 'SOC-SA', 'type_document' => 'pv_ca', 'version' => '2.1',
                'nom'  => "PV du conseil d'administration SA",
                'src'  => 'Modèles finaux 2026-12/SA/pv-ca-sa.docx',
                'dest' => 'modeles/societe/pv-ca-sa.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SAU (SOC-SAU) — 2026-12-22, décisions #193 et #196, plan `docs/kit-modeles/11`
            //
            // Deux circuits, donc deux variantes (`VarianteSau`). Les documents remis ne couvrent
            // ni l'un ni l'autre en entier : ce qui manque est un marque-place **inactif** (`src`
            // null), que le récapitulatif annonce « sans modèle » — l'étude n'a pas fourni la
            // rédaction, elle ne s'invente pas. Fournie, elle se pose sur le même nom.
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SAU', 'type_document' => 'statuts', 'version' => '1.0', 'variante' => 'administrateur_general',
                'nom'  => 'Statuts SAU avec Administrateur Général',
                'src'  => 'Modèles finaux 2026-12/SAU/statuts-sau.docx',
                'dest' => 'modeles/societe/statuts-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'attestation', 'version' => '1.0',
                'nom'  => 'Attestation de dépôt du capital SAU',
                'src'  => 'Modèles finaux 2026-12/SAU/attestation-capital-sau.docx',
                'dest' => 'modeles/societe/attestation-capital-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'dnsv', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => "DNSV SAU avec Conseil d'Administration",
                'src'  => 'Modèles finaux 2026-12/SAU/dnsv-sau.docx',
                'dest' => 'modeles/societe/dnsv-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'depot_actes', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => "Acte de dépôt SAU avec Conseil d'Administration",
                'src'  => 'Modèles finaux 2026-12/SAU/depot-actes-sau.docx',
                'dest' => 'modeles/societe/depot-actes-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'bulletin', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => "Bulletin de souscription SAU avec Conseil d'Administration",
                'src'  => 'Modèles finaux 2026-12/SAU/bulletin-sau.docx',
                'dest' => 'modeles/societe/bulletin-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'rccm', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => "RCCM SAU avec Conseil d'Administration",
                'src'  => 'Modèles finaux 2026-12/SAU/rccm-sau.docx',
                'dest' => 'modeles/societe/rccm-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'rccm', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => "RCCM Mo Bis SAU avec Conseil d'Administration",
                'src'  => 'Modèles finaux 2026-12/SAU/rccm-bis-sau.docx',
                'dest' => 'modeles/societe/rccm-bis-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'statuts', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => "Statuts SAU avec Conseil d'Administration",
                'src'  => null,
                'dest' => 'modeles/societe/statuts-sau-conseil.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'pv_constitutif', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => 'PV des décisions constitutives SAU',
                'src'  => null,
                'dest' => 'modeles/societe/pv-decisions-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'pv_ca', 'version' => '1.0', 'variante' => 'conseil_administration',
                'nom'  => "PV du premier Conseil d'Administration SAU",
                'src'  => null,
                'dest' => 'modeles/societe/pv-ca-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'insertion', 'version' => '1.0',
                'nom'  => 'Insertion au JORG SAU',
                'src'  => null,
                'dest' => 'modeles/societe/insertion-sau.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'dnsv', 'version' => '1.0', 'variante' => 'administrateur_general',
                'nom'  => 'DNSV SAU avec Administrateur Général',
                'src'  => 'Modèles finaux 2026-12/SAU/dnsv-sau-ag.docx',
                'dest' => 'modeles/societe/dnsv-sau-ag.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'bulletin', 'version' => '1.0', 'variante' => 'administrateur_general',
                'nom'  => 'Bulletin de souscription SAU avec Administrateur Général',
                'src'  => 'Modèles finaux 2026-12/SAU/bulletin-sau-ag.docx',
                'dest' => 'modeles/societe/bulletin-sau-ag.docx',
            ],
            [
                'code' => 'SOC-SAU', 'type_document' => 'rccm', 'version' => '1.0', 'variante' => 'administrateur_general',
                'nom'  => 'RCCM SAU avec Administrateur Général',
                'src'  => 'Modèles finaux 2026-12/SAU/rccm-sau-ag.docx',
                'dest' => 'modeles/societe/rccm-sau-ag.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SNC, GIE, DIS  — pas de fichiers sources, placeholder actif
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SOC-SNC', 'type_document' => 'statuts', 'version' => '1.0',
                'nom'  => 'Statuts SNC',
                'src'  => null,
                'dest' => 'modeles/societe/statuts-snc.docx',
            ],
            [
                'code' => 'SOC-SNC', 'type_document' => 'insertion', 'version' => '1.0',
                'nom'  => 'Insertion au JORG SNC',
                'src'  => null,
                'dest' => 'modeles/societe/insertion-snc.docx',
            ],
            [
                'code' => 'SOC-SNC', 'type_document' => 'rccm', 'version' => '1.0',
                'nom'  => 'RCCM SNC',
                'src'  => null,
                'dest' => 'modeles/societe/rccm-snc.docx',
            ],
            [
                'code' => 'SOC-GIE', 'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'Acte constitutif GIE',
                'src'  => null,
                'dest' => 'modeles/societe/statuts-gie.docx',
            ],
            [
                'code' => 'SOC-GIE', 'type_document' => 'insertion', 'version' => '1.0',
                'nom'  => 'Insertion au JORG GIE',
                'src'  => null,
                'dest' => 'modeles/societe/insertion-gie.docx',
            ],
            [
                'code' => 'SOC-GIE', 'type_document' => 'rccm', 'version' => '1.0',
                'nom'  => 'RCCM GIE',
                'src'  => null,
                'dest' => 'modeles/societe/rccm-gie.docx',
            ],
            // Dissolution : deux phases, donc deux jeux de gabarits, distingués par la
            // `variante` du rattachement. Sans elle, le gabarit de dissolution serait proposé
            // sur un dossier de clôture — un rattachement `variante = null` couvre *toutes*
            // les variantes.
            //
            // Les quatre sont des marque-places (`src => null`, donc `est_actif = false`) :
            // l'étude n'a pas encore fourni les `.docx`. L'application reste cohérente sans
            // eux — elle affiche « attendu, gabarit manquant » plutôt que de se taire, ce que
            // corrige `ActesGeneratorService::actesPrevus()` pour les types déclinés.
            [
                'code' => 'SOC-DIS', 'variante' => 'dissolution',
                'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'Acte de dissolution et liquidation',
                // Balisé le 2026-09-29 depuis « PV DECISION ASSOCIE.docx » fourni par l'étude
                // (dossier L'OR D'AFRIQUE, décembre 2023). Mise en forme d'origine conservée :
                // seuls les pointillés et les valeurs propres à ce dossier ont été remplacés.
                'src'  => 'Liquidation/PV_DISSOLUTION_balises.docx',
                'dest' => 'modeles/societe/dissolution.docx',
            ],
            [
                'code' => 'SOC-DIS', 'variante' => 'dissolution',
                'type_document' => 'insertion', 'version' => '1.0',
                'nom'  => 'Insertion au JORG dissolution',
                // ⚠️ **Reconstruit**, pas converti : la source « MY_INSERTION.doc » est un
                // binaire OLE2 que PhpWord ne sait pas ouvrir, et aucun convertisseur n'était
                // disponible. Le texte a été extrait puis remonté en .docx. La mise en page est
                // donc approchée — l'étude doit relire le rendu avant le premier acte réel.
                'src'  => 'Liquidation/INSERTION_DISSOLUTION_balises.docx',
                'dest' => 'modeles/societe/insertion-dissolution.docx',
            ],
            [
                'code' => 'SOC-DIS', 'variante' => 'cloture_liquidation',
                'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'PV de clôture de liquidation',
                'src'  => null,
                'dest' => 'modeles/societe/cloture-liquidation.docx',
            ],
            [
                'code' => 'SOC-DIS', 'variante' => 'cloture_liquidation',
                'type_document' => 'declaration_rccm', 'version' => '1.0',
                'nom'  => 'Déclaration de radiation RCCM',
                'src'  => null,
                'dest' => 'modeles/societe/radiation-rccm.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // MODIFICATION DE STATUTS (SOC-MOD)
            // ════════════════════════════════════════════════════════════════
            // Aucun modèle n'existait pour ce type d'acte : un dossier de modification
            // arrivait donc en Édition sans aucun document à corriger, alors que la
            // procédure en produit jusqu'à cinq.
            //
            // ⚠️ `type_document` porte ici les slugs de
            // `TypeModificationStatutaire::documentsRequis()` : c'est par eux que
            // ActesGeneratorService retient les seuls modèles que les modifications
            // décidées exigent (un transfert de siège ne doit pas produire d'acte de
            // cession, une diminution de capital ne produit pas de DNSV).
            //
            // `src` reste `null` faute de gabarits reçus — les entrées sont donc créées
            // inactives, prêtes à recevoir leur .docx depuis Modèles d'actes.
            [
                'code' => 'SOC-MOD', 'type_document' => 'acte_cession', 'version' => '1.0',
                'nom'  => 'Acte de cession de parts sociales',
                'src'  => null,
                'dest' => 'modeles/societe/modification-acte-cession.docx',
            ],
            [
                'code' => 'SOC-MOD', 'type_document' => 'pv_modification', 'version' => '1.0',
                'nom'  => "Procès-verbal d'assemblée générale extraordinaire",
                'src'  => null,
                'dest' => 'modeles/societe/modification-pv-age.docx',
            ],
            [
                'code' => 'SOC-MOD', 'type_document' => 'dnsv', 'version' => '1.0',
                'nom'  => 'DNSV augmentation de capital',
                'src'  => null,
                'dest' => 'modeles/societe/modification-dnsv.docx',
            ],
            [
                'code' => 'SOC-MOD', 'type_document' => 'statuts_maj', 'version' => '1.0',
                'nom'  => 'Statuts mis à jour',
                'src'  => null,
                'dest' => 'modeles/societe/modification-statuts-maj.docx',
            ],
            [
                'code' => 'SOC-MOD', 'type_document' => 'declaration_rccm', 'version' => '1.0',
                'nom'  => 'Déclaration de modification RCCM',
                'src'  => null,
                'dest' => 'modeles/societe/modification-rccm.docx',
            ],
            [
                'code' => 'SOC-MOD', 'type_document' => 'page_garde', 'version' => '1.0',
                'nom'  => 'Page de garde modification',
                'src'  => null,
                'dest' => 'modeles/societe/modification-page-garde.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // VENTE AVEC TITRE FONCIER (VTE-IMM)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'VTE-IMM', 'type_document' => 'acte_principal', 'version' => '3.0',
                'nom'  => 'Acte authentique de vente immobilière',
                'src'  => "Modèles d'actes de vente avec titre foncier/CONTRAT DE VENTE .doc", // .doc → inactif
                'dest' => 'modeles/vente/vente-immobiliere.docx',
            ],
            [
                'code' => 'VTE-IMM', 'type_document' => 'page_garde', 'version' => '1.0',
                'nom'  => 'Page de garde vente immobilière',
                'src'  => "Modèles d'actes de vente avec titre foncier/PAGE DE GARDE.docx",
                'dest' => 'modeles/vente/page-garde-vente-tf.docx',
            ],
            [
                'code' => 'VTE-IMM', 'type_document' => 'bordereau', 'version' => '1.0',
                'nom'  => 'Tableau de bordereau vente',
                'src'  => "Modèles d'actes de vente avec titre foncier/TABLEAU DE BORDEREAU.doc", // .doc → inactif
                'dest' => 'modeles/vente/bordereau-vente.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // VENTE SANS TITRE FONCIER (VTE-SAN)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'VTE-SAN', 'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'Acte authentique de vente immobilière sans titre foncier',
                'src'  => "Modèles d'actes de vente sans titre foncier/CONTRAT DE VENTE .doc", // .doc → inactif
                'dest' => 'modeles/vente/vente-sans-titre.docx',
            ],
            [
                'code' => 'VTE-SAN', 'type_document' => 'page_garde', 'version' => '1.0',
                'nom'  => 'Page de garde vente sans titre foncier',
                'src'  => "Modèles d'actes de vente sans titre foncier/PAGE DE GARDE.docx",
                'dest' => 'modeles/vente/page-garde-vente-san.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // CESSION FONDS DE COMMERCE (VTE-FDS)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'VTE-FDS', 'type_document' => 'acte_principal', 'version' => '1.8',
                'nom'  => 'Cession de fonds de commerce',
                'src'  => null,
                'dest' => 'modeles/vente/cession-fonds.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // BAIL D'HABITATION (BAI-HAB)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'BAI-HAB', 'type_document' => 'acte_principal', 'version' => '1.5',
                'nom'  => "Bail d'habitation notarié",
                'src'  => 'Contrat de bail à habitation/CONTRAT DE BAIL.docx',
                'dest' => 'modeles/bail/bail-habitation.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // BAIL COMMERCIAL (BAI-COM)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'BAI-COM', 'type_document' => 'acte_principal', 'version' => '2.0',
                'nom'  => 'Bail commercial notarié',
                'src'  => null,
                'dest' => 'modeles/bail/bail-commercial.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // BAIL À CONSTRUCTION (BAI-CON)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'BAI-CON', 'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'Bail à construction notarié',
                'src'  => 'modele bail a construction/BAIL A CONSTRUCTION.docx',
                'dest' => 'modeles/bail/bail-construction.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // HYPOTHÈQUE CONVENTIONNELLE (HYP-CON)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'HYP-CON', 'type_document' => 'acte_principal', 'version' => '2.2',
                'nom'  => "Constitution d'hypothèque",
                'src'  => null,
                'dest' => 'modeles/hypotheque/constitution-hyp.docx',
            ],
            [
                'code' => 'HYP-CON', 'type_document' => 'procedure', 'version' => '1.0',
                'nom'  => 'Note de procédure de sûreté réelle',
                'src'  => null,
                'dest' => 'modeles/hypotheque/procedure-surete.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // MAINLEVÉE (HYP-MAI)
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'HYP-MAI', 'type_document' => 'acte_principal', 'version' => '1.3',
                'nom'  => "Mainlevée d'hypothèque",
                'src'  => null,
                'dest' => 'modeles/hypotheque/mainlevee.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // SUCCESSION / DONATION / MARIAGE
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'SUC-DEC', 'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'Déclaration de succession',
                'src'  => null,
                'dest' => 'modeles/succession/declaration.docx',
            ],
            [
                'code' => 'SUC-PAR', 'type_document' => 'acte_principal', 'version' => '1.2',
                'nom'  => 'Acte de partage successoral',
                'src'  => null,
                'dest' => 'modeles/succession/partage.docx',
            ],
            [
                'code' => 'DON-SIM', 'type_document' => 'acte_principal', 'version' => '1.5',
                'nom'  => 'Acte de donation simple',
                'src'  => null,
                'dest' => 'modeles/donation/donation-simple.docx',
            ],
            [
                'code' => 'DON-PAR', 'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'Donation-partage à titre anticipatif',
                'src'  => null,
                'dest' => 'modeles/donation/donation-partage.docx',
            ],
            [
                'code' => 'MAR-COM', 'type_document' => 'acte_principal', 'version' => '1.0',
                'nom'  => 'Contrat de mariage (régime de communauté)',
                'src'  => null,
                'dest' => 'modeles/mariage/contrat-mariage.docx',
            ],

            // ════════════════════════════════════════════════════════════════
            // PROCURATIONS
            // ════════════════════════════════════════════════════════════════
            [
                'code' => 'PRO-GEN', 'type_document' => 'acte_principal', 'version' => '2.3',
                'nom'  => 'Procuration générale',
                'src'  => null,
                'dest' => 'modeles/procuration/procuration-generale.docx',
            ],
            [
                'code' => 'PRO-SPE', 'type_document' => 'acte_principal', 'version' => '1.1',
                'nom'  => 'Procuration spéciale de vente',
                'src'  => null,
                'dest' => 'modeles/procuration/procuration-vente.docx',
            ],

        ];

        // ──────────────────────────────────────────────────────────────────────
        // Traitement : copie + création des enregistrements
        // ──────────────────────────────────────────────────────────────────────
        foreach ($mappings as $m) {
            $typeActeId = $types[$m['code']] ?? null;
            if (! $typeActeId) {
                continue;
            }

            $estActif = false;

            // Tenter la copie si une source est définie
            if ($m['src'] !== null) {
                $srcAbs = $srcBase . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $m['src']);

                $srcExt = strtolower(pathinfo($srcAbs, PATHINFO_EXTENSION));

                if ($srcExt === 'docx' && file_exists($srcAbs)) {
                    $destAbs = Storage::disk('local')->path($m['dest']);
                    $destDir = dirname($destAbs);

                    if (! is_dir($destDir)) {
                        mkdir($destDir, 0755, true);
                    }

                    if (! file_exists($destAbs)) {
                        copy($srcAbs, $destAbs);
                    }

                    $estActif = true;
                }
                // .doc existant → enregistrement inactif, fichier non copié
                // (PhpWord ne supporte pas le format .doc binaire)
            }
            // src === null → placeholder, est_actif = false

            // Clé d'idempotence : le **nom** seul, `type_acte_id` ayant disparu. Les 68 modèles
            // seedés portent 68 noms distincts — un test le verrouille, sans quoi une reprise
            // écraserait silencieusement un gabarit par un autre.
            $modele = ModeleActe::firstOrCreate(
                ['nom' => $m['nom']],
                [
                    'type_document'  => $m['type_document'],
                    'chemin_fichier' => $m['dest'],
                    'version'        => $m['version'],
                    'est_actif'      => $estActif,
                    'updated_by'     => $admin?->id,
                ]
            );

            // L'applicabilité ne vient plus d'une colonne : elle se déclare. `firstOrCreate` pour
            // rester relançable sans dupliquer le rattachement.
            //
            // ⚠️ `$m['variante'] ?? null` **explicitement** : sans la coalescence, les 66 entrées
            // qui ne déclarent pas de variante lèveraient une erreur d'index — et avec une
            // valeur par défaut mal choisie, elles changeraient de sens en silence.
            $variante = $m['variante'] ?? null;

            // ⚠️ Un rattachement `variante = null` **préexistant** couvre toutes les variantes.
            // En laisser un à côté d'un rattachement ciblé ferait servir le gabarit de la
            // phase 1 à la phase 2 : on le met donc à jour, on n'en ajoute pas un second.
            // Le cas n'est pas théorique — les deux gabarits de dissolution ont été seedés
            // sans variante avant le 2026-09-28.
            $ouvert = $variante !== null
                ? $modele->rattachements()->where('type_acte_id', $typeActeId)->whereNull('variante')->first()
                : null;

            if ($ouvert) {
                $ouvert->update(['variante' => $variante]);

                continue;
            }

            $modele->rattachements()->firstOrCreate(['type_acte_id' => $typeActeId, 'variante' => $variante]);
        }
    }
}
