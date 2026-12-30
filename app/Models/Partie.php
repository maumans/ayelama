<?php

namespace App\Models;

use App\Enums\FormeTitreRepresentation;
use App\Enums\MotifRepresentation;
use App\Enums\VarianteSuccursale;
use App\Support\LibellesQuestionnaires;
use App\Support\SuccessionVente;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Partie extends Model
{
    // Ne reprend pas les documents d'un prédécesseur au même numéro (décision #188).
    use \App\Concerns\NHeritePasDeDocuments;
    protected $fillable = [
        'dossier_id', 'client_id', 'nom', 'role', 'type_personne', 'cni',
        'telephone', 'adresse', 'email',
        // Emplacement de cette partie dans le questionnaire — renseigné par le
        // frontend, seul détenteur du schéma (voir la migration
        // add_donnees_mapping_to_parties_table et ClientProjectionService).
        'donnees_prefixe', 'donnees_bloc', 'donnees_index',
        // Ventes seulement — voir App\Support\SignaturesVente.
        'date_signature',
        // Représentation : portée par le REPRÉSENTÉ (un mandataire sert plusieurs
        // mandants, chacun avec son propre titre).
        'represente_par_partie_id', 'representation_motif', 'representation_qualite',
        'representation_titre_forme', 'representation_titre_date',
        'representation_titre_autorite', 'representation_titre_reference',
    ];

    protected function casts(): array
    {
        return [
            'donnees_index'              => 'integer',
            'representation_motif'       => MotifRepresentation::class,
            'representation_titre_forme' => FormeTitreRepresentation::class,
            'representation_titre_date'  => 'date',
            'date_signature'             => 'date',
        ];
    }

    /**
     * Avant de supprimer une partie, délier ceux qu'elle représente.
     *
     * La clé étrangère est auto-référente et `ON DELETE SET NULL`, sur une table par ailleurs
     * détruite en cascade par `dossiers.id`. MySQL est capricieux sur cette combinaison — il
     * peut refuser la cascade tant qu'une référence interne subsiste — là où SQLite, qui
     * reconstruit la table, ne dit rien. Le test passerait, la suppression d'un dossier
     * échouerait en développement. On délie donc explicitement, avant.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $partie) {
            static::where('represente_par_partie_id', $partie->id)
                ->update(['represente_par_partie_id' => null]);
        });
    }

    /**
     * Cette partie est-elle projetable dans le questionnaire, c'est-à-dire liée à
     * une fiche client ET localisée dans le schéma ?
     *
     * Deux localisations possibles : un préfixe pour une section scalaire
     * (`pp.`, `ger.`…), ou un bloc répétable + index (`associes[1]`). Les items de
     * bloc n'ont pas de préfixe — leurs clés sont à plat dans l'item.
     */
    public function estProjetable(): bool
    {
        return $this->client_id !== null && $this->estLocalisee();
    }

    /**
     * Cette partie occupe-t-elle un emplacement du questionnaire ?
     *
     * Distinguée de `estProjetable()` parce que la **mention de comparution** doit être écrite
     * même pour une personne sans fiche client (saisie libre) : sans fiche il n'y a pas
     * d'identité à projeter, mais il y a toujours une façon de comparaître à restituer dans
     * l'acte. Un représentant, lui, n'est jamais localisé pour lui-même.
     */
    public function estLocalisee(): bool
    {
        return filled($this->donnees_prefixe) || filled($this->donnees_bloc);
    }

    /**
     * Restreint aux parties projetables — même condition que estProjetable(),
     * exprimée en SQL pour filtrer les dossiers d'un client sans les charger tous.
     */
    public function scopeProjetables($query)
    {
        return $query->whereNotNull('client_id')
            ->where(fn ($q) => $q->whereNotNull('donnees_prefixe')->orWhereNotNull('donnees_bloc'));
    }

    /**
     * Restreint aux parties localisées, avec ou sans fiche client — miroir SQL de
     * `estLocalisee()`. Sert à `reprojeterDossiersDuClient()`, qui doit aussi retrouver les
     * dossiers où le client corrigé n'est **que** représentant : sans ce scope, corriger la
     * fiche d'un mandataire ne toucherait aucun dossier.
     */
    public function scopeLocalisees($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('donnees_prefixe')->orWhereNotNull('donnees_bloc'));
    }

    /** La personne qui comparaît pour celle-ci, le cas échéant. */
    public function representant()
    {
        return $this->belongsTo(self::class, 'represente_par_partie_id');
    }

    /** Les parties que celle-ci représente — plusieurs, couramment. */
    public function representes()
    {
        return $this->hasMany(self::class, 'represente_par_partie_id');
    }

    /** Cette partie se fait-elle représenter, et par quelqu'un de désigné ? */
    public function estRepresentee(): bool
    {
        return $this->representation_motif !== null && $this->represente_par_partie_id !== null;
    }

    /**
     * Fonctions d'un dirigeant de SAS / SASU, telles que le questionnaire les enregistre dans la
     * ligne du bloc `dirigeants`. Miroir de `FONCTIONS_DIRIGEANT` dans questionnaires.js,
     * verrouillé par `DirigeantsSasTest`.
     */
    public const FONCTIONS_DIRIGEANT = ['Président', 'Directeur Général', 'Directeur Général Adjoint'];

    public const FONCTION_PRESIDENT = 'Président';

    /**
     * Fonctions d'un membre du Conseil d'Administration d'une SA, telles que la ligne du bloc
     * `administrateurs` les enregistre. Miroir de `FONCTIONS_ADMINISTRATEUR` dans questionnaires.js,
     * verrouillé par `QuestionnaireSaTest` (2026-12-11).
     */
    public const FONCTIONS_ADMINISTRATEUR = [self::FONCTION_PCA, 'Administrateur'];

    public const FONCTION_PCA = "Président du Conseil d'Administration";

    /**
     * Direction d'une SAU **sans** conseil (statuts AMCO, art. 15 ; décision #194). Miroir de
     * `FONCTIONS_ADMINISTRATEUR_GENERAL` dans questionnaires.js, verrouillé par `QuestionnaireSauTest`.
     */
    public const FONCTIONS_ADMINISTRATEUR_GENERAL = [self::FONCTION_ADMINISTRATEUR_GENERAL, 'Administrateur Général Adjoint'];

    public const FONCTION_ADMINISTRATEUR_GENERAL = 'Administrateur Général';

    /**
     * Fonctions qui font d'une ligne le **représentant légal** de la société : le Président d'une
     * SAS / SASU, le PCA d'une SA (`Societe::gerantActuel()`).
     */
    public const FONCTIONS_REPRESENTANT_LEGAL = [self::FONCTION_PRESIDENT, self::FONCTION_PCA, self::FONCTION_ADMINISTRATEUR_GENERAL];

    /** Pièces d'un immeuble vendu qui alertent sans bloquer, avec ou sans titre foncier. */
    private const PIECES_IMMEUBLE_FACULTATIVES = [
        'permis_construire'     => 'Permis de construire (facultatif)',
        'certificat_conformite' => 'Certificat de conformité (facultatif)',
        'quitus_seg'            => 'Quitus SEG (facultatif)',
        'quitus_edg'            => 'Quitus EDG (facultatif)',
        'quitus_orange'         => 'Quitus Orange (facultatif)',
        'rapport_expertise'     => "Rapport d'expertise (facultatif)",
        'quittance_fonciere'    => 'Quittance foncière (facultatif)',
        'bail'                  => 'Bail en cours (facultatif)',
    ];

    /**
     * Pièces demandées dont l'absence n'empêche pas d'avancer — « en alerte seulement » dans le
     * cahier des charges du module Vente. À distinguer de PIECES_A_CONFIRMER, dont la nature même
     * reste à arbitrer.
     */
    public const PIECES_FACULTATIVES = [
        'acte_achat', 'permis_construire', 'certificat_conformite', 'quitus_seg', 'quitus_edg',
        'quitus_orange', 'rapport_expertise', 'quittance_fonciere', 'bail', 'justificatif_achat',
    ];

    /** Rôles des ventes : leurs pièces ne sont exigées que des dossiers ouverts depuis le lot 3. */
    public const ROLES_VENTE = ['vendeur', 'acheteur', 'co_vendeur', 'co_acheteur', 'heritier'];

    /** Type d'acte ⇒ rôle ⇒ jeu qui **s'ajoute** à celui de la personne. */
    private const PIECES_PAR_TYPE_ACTE = [
        'VTE-IMM' => ['vendeur' => 'bien_titre_foncier'],
        'VTE-SAN' => ['vendeur' => 'bien_sans_titre'],
        'VTE-MEU' => ['vendeur' => 'bien_meubles'],
    ];

    /**
     * Pièces qu'**une seule** ligne d'un bloc apporte pour les autres (vente par des héritiers,
     * 2026-12-30). Le bien et le jugement ne sont à personne en particulier : les réclamer à chaque
     * héritier ferait déposer treize fois le même document. `designe` : la ligne cochée, à défaut la
     * première ; `memes` : la première de celles qui partagent ce champ.
     *
     * Servi au frontend (`parLigne`) et rejoué par `piecesRequises.js`.
     */
    private const PIECES_PAR_LIGNE = [
        'VTE-IMM' => ['heritier' => [
            ['designe' => 'administrateur', 'jeu' => 'succession'],
            ['designe' => 'administrateur', 'jeu' => 'bien_titre_foncier'],
            ['memes' => 'branche', 'sauf' => SuccessionVente::DIRECT, 'jeu' => 'succession_branche'],
        ]],
        'VTE-SAN' => ['heritier' => [
            ['designe' => 'administrateur', 'jeu' => 'succession'],
            ['designe' => 'administrateur', 'jeu' => 'bien_sans_titre'],
            ['memes' => 'branche', 'sauf' => SuccessionVente::DIRECT, 'jeu' => 'succession_branche'],
        ]],
    ];

    /**
     * Pièces requises par rôle (+ type de personne pour un associé) — reflète le
     * questionnaire papier officiel (constitution SARL/SARLU). Toutes les catégories
     * listées ici doivent rester exclues du tableau générique `pieces` exposé au
     * frontend (voir DossierController::dossierDetailToArray()) pour éviter un doublon
     * d'affichage avec la checklist typée.
     */
    private const PIECES_REQUISES = [
        'associe_physique' => [
            'cni'                  => 'CNI / Passeport',
            'certificat_residence' => 'Certificat de résidence',
            'photo_secondaire'     => 'Deux photos d\'identité',
        ],
        // Règle 6 du CR de juillet 2026 : quand une personne morale est associée, « le PV
        // de l'assemblée générale de la société associée est OBLIGATOIRE ». L'entrée
        // unique « Déclaration RCCM **ou** PV de délibération » rendait de fait le PV
        // facultatif — l'alternative suffisait à cocher la pièce. Les deux sont désormais
        // distinctes et toutes deux exigées.
        'associe_morale' => [
            'statuts'          => 'Statuts',
            'declaration_rccm' => 'Déclaration RCCM',
            'pv_ag'            => "PV de l'assemblée générale autorisant la participation",
            'cni_representant' => 'CNI/passeport du représentant légal',
        ],
        'gerant' => [
            'cni'                  => 'CNI / Passeport',
            'certificat_residence' => 'Certificat de résidence',
            'photo_secondaire'     => 'Deux photos d\'identité',
        ],

        // ── Représentation (2026-09-24) ──────────────────────────────────────

        // Le représentant comparaît, il n'est **pas** partie à l'acte : on vérifie qui il est,
        // rien de plus. Ni certificat de résidence ni photos d'identité — ceux-là attestent du
        // rattachement d'une partie à l'acte, et il n'en est pas une.
        'mandataire' => [
            'cni' => 'CNI / Passeport du représentant',
        ],

        // Les titres sont portés par le REPRÉSENTÉ : c'est son mandat. Trois mandants
        // représentés par le même homme, c'est trois procurations et une seule CNI.
        'titre_procuration' => [
            'procuration' => 'Procuration',
        ],
        'titre_legale' => [
            // ⚠️ Libellé délibérément prudent : le document guinéen qui établit une tutelle
            // n'a pas été arbitré avec l'étude. Déclaré ici et nulle part ailleurs, et rendu
            // non bloquant par PIECES_A_CONFIRMER tant que la réponse n'est pas connue.
            'acte_tutelle' => 'Décision désignant le tuteur ou le curateur (forme à préciser)',
        ],
        // ── Ventes (module Vente, lot 3) ─────────────────────────────────────
        // Chaque personne apporte sa pièce d'identité, chaque société son RCCM ; celle du
        // représentant est demandée au représentant lui-même.
        'partie_vente' => [
            'cni' => "Pièce d'identité",
        ],
        'partie_vente_morale' => [
            'declaration_rccm' => 'RCCM',
        ],
        // Les pièces du **bien** : c'est le vendeur qui les apporte, elles sont donc les siennes.
        // « (facultatif) » : demandées, jamais bloquantes — voir PIECES_FACULTATIVES.
        'bien_titre_foncier' => [
            'titre_foncier' => 'Titre foncier',
            'acte_achat'    => "Acte d'achat du vendeur (facultatif)",
        ] + self::PIECES_IMMEUBLE_FACULTATIVES,
        'bien_sans_titre' => [
            'acte_acquisition' => "Acte d'acquisition du vendeur",
            'plan_masse'       => 'Plan de masse',
        ] + self::PIECES_IMMEUBLE_FACULTATIVES,
        // ── Vente par des héritiers (2026-12-30) ─────────────────────────────
        'succession' => [
            'jugement_heredite'  => "Jugement d'hérédité",
            'pv_conseil_famille' => 'Procès-verbal de conseil de famille',
        ],
        'succession_branche' => [
            'jugement_branche' => "Jugement d'hérédité de la branche",
        ],
        'bien_meubles' => [
            'justificatif_achat' => "Justificatif d'achat des meubles (facultatif)",
        ],
        // Aucun jeu pour l'organique : le PV d'assemblée et la déclaration RCCM sont déjà
        // collectés par `associe_morale`. Voir MotifRepresentation::jeuDePiecesDuTitre().
    ];

    /**
     * Pièces exigées dont **la nature même** reste à arbitrer avec l'étude.
     *
     * Elles apparaissent à la checklist, avec leur libellé prudent, mais ne bloquent pas
     * l'avancement : refuser de sortir d'Initialisation pour un document qu'on ne sait pas
     * nommer serait inventer une contrainte. Le jour où l'étude tranche, on retire l'entrée
     * d'ici et le blocage s'applique — sans autre changement.
     */
    public const PIECES_A_CONFIRMER = ['acte_tutelle'];

    /**
     * Pièces qu'on ne propose **jamais** à la reprise depuis un autre dossier.
     *
     * Une procuration vaut pour un acte déterminé : la reprendre d'un dossier antérieur ferait
     * comparaître un mandataire sur un pouvoir qui ne couvre pas l'opération. Une décision de
     * tutelle, à l'inverse, est un attribut durable de la personne : elle reste reprenable,
     * avec sa date, comme le mécanisme le prévoit déjà.
     */
    private const PIECES_NON_REPRENABLES = ['procuration', 'pv_conseil_famille'];

    /**
     * Rôle → jeu de pièces. Table de correspondance plutôt qu'une cascade de `in_array`,
     * pour que l'ajout d'un rôle (les modifications statutaires en ont apporté quatre) soit
     * une ligne de données et non une branche de logique supplémentaire.
     *
     * Ne figurent pas ici, volontairement : `gerant_sortant`, `president_seance`,
     * `secretaire_seance`. Ces personnes sont **mentionnées** à l'acte, elles n'y apportent
     * rien — exiger leur CNI bloquerait le dossier pour une pièce que l'étude n'a aucune
     * raison de réclamer (un gérant révoqué, a fortiori décédé, ne fournit plus de
     * justificatif).
     */
    private const JEU_PAR_ROLE = [
        'associe'        => 'associe_physique',
        'associe_unique' => 'associe_physique',
        'gerant'         => 'gerant',
        // Modification statutaire (2026-08-11) : ces rôles apportent les mêmes pièces
        // d'identité qu'un associé à la constitution — c'est la même vérification
        // d'identité, sur un acte différent.
        'cedant'         => 'associe_physique',
        'cessionnaire'   => 'associe_physique',
        'souscripteur'   => 'associe_physique',
        'gerant_entrant' => 'gerant',
        // Dirigeant de SAS / SASU (2026-12-10) : le questionnaire SAS de l'étude réclame « POUR
        // LES DIRIGEANTS » pièce d'identité, certificat de résidence et deux photos — exactement
        // le jeu du gérant. Pas de jeu propre pour une liste identique.
        'dirigeant'      => 'gerant',
        // Actionnaire de SA (2026-12-11) : le questionnaire SA de l'étude, colonne « POUR LES
        // ACTIONNAIRES », réclame d'une personne physique pièce, certificat de résidence et deux
        // photos, d'une personne morale statuts, RCCM, PV d'autorisation et pièce du représentant
        // légal — les deux jeux d'un associé, à la lettre. Il était « jamais arbitré » dans
        // ROLES_SANS_PIECES ; le questionnaire l'arbitre.
        'actionnaire'    => 'associe_physique',
        // Directeur Général et DGA d'une SA (2026-12-11) : « Dirigeants sociaux » du questionnaire
        // SA de l'étude, même jeu que les administrateurs (rôle `dirigeant`). Un rôle distinct
        // parce qu'un rôle désigne une seule carte du questionnaire (formulaire public, demandes).
        'directeur_general' => 'gerant',
        // Administrateur Général d'une SAU et son adjoint (2026-12-22) : dirigeants sociaux eux aussi,
        // même jeu. Rôle propre, un rôle ne désignant qu'une carte du questionnaire.
        'administrateur_general' => 'gerant',
        // Requérant d'une SA (DNS, dépôt des PV) : il comparaît pour la société en formation, en
        // vertu des pouvoirs de l'AG constitutive — un mandataire. On vérifie qui il est, rien de
        // plus : le jeu du représentant.
        'requerant'      => 'mandataire',
        // Représentant, quel que soit le motif : un seul rôle, la distinction étant portée
        // par le motif du lien (MotifRepresentation::ROLE). Trois rôles dupliqueraient
        // l'information, et un mandataire servant à la fois un associé et un cédant n'aurait
        // aucune valeur cohérente.
        'mandataire'     => 'mandataire',
        // Succursale (2026-11-30) : la societe mere apporte **exactement** les quatre pieces du
        // jeu `associe_morale` -- Statuts, Declaration RCCM, PV de l'assemblee, piece d'identite
        // du representant legal. Mesure sur le questionnaire succursale de l'etude, dont la
        // colonne « POUR LA SOCIETE MERE » liste « Statuts / RCCM / Proces-Verbal / P.I
        // representant legal » : les quatre entrees coincident une a une. Pas de cinquieme jeu.
        // Elle figure aussi dans ROLES_ADMETTANT_PERSONNE_MORALE : une societe mere est une
        // personne morale par definition, et les deux chemins de resolution (`moraleParRole`
        // puis `parRole`) donnent alors le meme jeu, quelle que soit la nature transmise.
        'societe_mere'   => 'associe_morale',
        // Ventes (lot 3). `co_*` : les personnes ajoutées du même côté — un rôle ne désigne qu'une
        // carte du questionnaire.
        'vendeur'        => 'partie_vente',
        'acheteur'       => 'partie_vente',
        'co_vendeur'     => 'partie_vente',
        'co_acheteur'    => 'partie_vente',
        // Vente par des héritiers (2026-12-30) : chacun apporte sa pièce d'identité.
        'heritier'       => 'partie_vente',
    ];

    /**
     * Rôles dont une **personne morale** doit produire le jeu de pièces d'une société
     * associée (statuts, déclaration RCCM, PV d'AG autorisant l'opération, CNI du
     * représentant légal — règle 6 du CR de juillet 2026).
     *
     * `gerant_entrant` en est exclu : la gérance d'une SARL est exercée par une personne
     * physique.
     */
    private const ROLES_ADMETTANT_PERSONNE_MORALE = [
        'associe', 'associe_unique', 'cedant', 'cessionnaire', 'souscripteur', 'actionnaire',
        // Toujours morale, jamais physique -- voir JEU_PAR_ROLE.
        'societe_mere',
    ];

    /**
     * Rôles tenus **par une société, jamais par une personne** (2026-12-24).
     *
     * Le sélecteur ne propose plus que des sociétés pour eux ; ceci est la dernière ligne, pour un
     * brouillon ancien ou un envoi forgé (`StoreDossierRequest::partiesRules()`). Miroir de ce que
     * `natureAttendue()` (partiesPayload.js) déduit du schéma — contrôle Q de
     * `tools/verifier-sections-questionnaire.mjs`.
     */
    public const ROLES_SOCIETE = ['societe_mere', 'creancier'];

    /**
     * Rôles d'un questionnaire qui n'appellent **aucune** pièce, et pourquoi.
     *
     * Contrepartie de JEU_PAR_ROLE : tout `clientRole` déclaré dans `questionnaires.js`
     * doit figurer dans l'une ou l'autre de ces deux tables, jamais dans aucune. Sans ce
     * « aucune pièce, décidé » explicite, l'oubli d'un rôle est indistinguable d'un rôle
     * délibérément sans pièce — c'est exactement ce qui a laissé `cedant`, `cessionnaire`,
     * `souscripteur` et `gerant_entrant` sans checklist côté écran pendant des mois.
     *
     * PiecesRequisesParRoleTest interdit la troisième possibilité.
     */
    private const ROLES_SANS_PIECES = [
        // Mentionnés à l'acte, ils n'y apportent rien : réclamer leur CNI bloquerait le
        // dossier pour une pièce que l'étude n'a aucune raison d'exiger (un gérant révoqué,
        // a fortiori décédé, ne fournit plus de justificatif).
        'gerant_sortant', 'president_seance', 'secretaire_seance',
        // Professionnels désignés à l'acte, dont l'agrément — et non l'identité — fait foi.
        'commissaire_titulaire', 'commissaire_suppleant', 'administrateur', 'liquidateur',
        // ⚠️ Jamais arbitré, pas « décidé sans pièces ». Ces rôles figuraient dans la liste
        // blanche de Create.jsx, qui leur affichait une checklist toujours vide faute de jeu
        // déclaré ici. Le comportement est donc inchangé — mais il est désormais écrit, et
        // c'est le seul endroit où le corriger le jour où l'étude tranchera.
        'bailleur', 'locataire', 'creancier', 'debiteur',
        'membre',
        // Associés de la société mère d'une succursale (2026-12-24) : ils signent le PV que l'étude
        // rédige. Le questionnaire de l'étude n'exige de pièces que de la société mère et du
        // représentant légal.
        'associe_mere',
    ];

    /**
     * Pièces qui **ne sont pas** à fournir selon une réponse du questionnaire — rôle ⇒ conditions.
     *
     * Succursale : le procès-verbal de la société mère est une pièce quand le client l'apporte, un
     * acte du dossier quand l'étude le rédige. L'exiger dans le second cas bloquerait la sortie
     * d'Initialisation pour un document produit à l'étape suivante.
     *
     * @return array<string, list<array{champ: string, valeur: string|bool, retire: list<string>, sauf?: bool}>>
     */
    public static function piecesSelonQuestionnaire(): array
    {
        // Un terrain nu n'a pas de permis ; un bien libre n'a pas de bail. `sauf` : la règle
        // s'applique tant que la réponse n'est **pas** celle-là.
        $duBien = [
            ['champ' => 'bien.bati', 'valeur' => 'Non bâti', 'retire' => ['permis_construire', 'certificat_conformite']],
            ['champ' => 'bien.occupe', 'valeur' => true, 'retire' => ['bail'], 'sauf' => true],
        ];

        return [
            'societe_mere' => [
                ['champ' => VarianteSuccursale::CLE, 'valeur' => VarianteSuccursale::PvEtude->label(), 'retire' => ['pv_ag']],
            ],
            'vendeur' => $duBien,
            // Le procès-verbal que l'étude rédige est un acte du dossier, pas une pièce à fournir.
            'heritier' => [...$duBien, ['champ' => SuccessionVente::CLE_PV, 'valeur' => SuccessionVente::PV_FOURNI, 'retire' => ['pv_conseil_famille'], 'sauf' => true]],
        ];
    }

    public static function categoriesPiecesRequises(): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map('array_keys', self::PIECES_REQUISES)))));
    }

    /**
     * La règle « rôle → jeu de pièces », servie en **données** au frontend.
     *
     * Elle y était réécrite quatre fois — RepeatableGroup.jsx, Create.jsx, Show.jsx, plus la
     * normalisation physique/morale de partiesPayload.js — et les quatre copies divergeaient :
     * trois rôles couverts sur sept, et deux écrans qui n'affichaient pas la même chose pour le
     * même dossier. `piecesRequisesParCle()` ne suffisait pas : elle expose la table des jeux,
     * pas la règle qui choisit le jeu. C'est la règle qui manquait.
     *
     * @return array<string, string> rôle → clé de jeu
     */
    public static function jeuParRole(): array
    {
        return self::JEU_PAR_ROLE;
    }

    /**
     * Rôle → jeu applicable quand la personne est **morale**.
     *
     * Une map et non la liste ROLES_ADMETTANT_PERSONNE_MORALE : ainsi le nom du jeu
     * (`associe_morale`) reste déclaré ici, et le résolveur JS n'a plus aucun nom de jeu en
     * dur — condition pour que le test de parité puisse l'affirmer.
     *
     * @return array<string, string>
     */
    public static function jeuMoraleParRole(): array
    {
        return array_fill_keys(self::ROLES_ADMETTANT_PERSONNE_MORALE, 'associe_morale')
            + array_fill_keys(self::ROLES_VENTE, 'partie_vente_morale');
    }

    /**
     * Tous les rôles qu'une partie peut tenir : ceux qui ont un jeu de pièces et ceux qui n'en ont
     * délibérément aucun. `PiecesRequisesParRoleTest` garantit que chaque `clientRole` du
     * questionnaire figure dans l'une des deux tables — cette union est donc exactement la liste
     * des rôles que le formulaire peut émettre, plus le représentant (`mandataire`).
     *
     * Sert de liste blanche à `StoreDossierRequest::partiesRules()` depuis le 2026-11-26 : le rôle y
     * était une chaîne libre, ce qui laissait naître des parties « témoin » ou « accompagnateur »
     * sans place dans aucun acte. Un rôle inconnu échoue désormais à la validation, bruyamment.
     *
     * @return array<int, string>
     */
    public static function rolesConnus(): array
    {
        return array_values(array_unique(array_merge(array_keys(self::JEU_PAR_ROLE), self::ROLES_SANS_PIECES)));
    }

    /** @return array<int, string> Rôles délibérément sans pièce — voir ROLES_SANS_PIECES. */
    public static function rolesSansPieces(): array
    {
        return self::ROLES_SANS_PIECES;
    }

    /**
     * Tout ce dont le frontend a besoin pour résoudre les pièces d'une personne, en un bloc.
     *
     * Servi à l'identique par `DossierController::create()` et `show()`. Les deux écrans
     * recevaient auparavant la seule table des jeux et recomposaient la règle chacun de son
     * côté — d'où deux affichages différents pour le même dossier. Un accesseur unique rend la
     * divergence impossible : il n'y a plus qu'une chose à passer.
     *
     * `$dossier` : une vente antérieure au lot 3 ne doit pas se voir proposer des pièces que
     * `piecesRequisesDefinition()` ne lui réclame pas.
     */
    public static function reglesPiecesRequises(?Dossier $dossier = null): array
    {
        $regles = self::reglesCompletes();

        if ($dossier && ! $dossier->pieces_vente_exigees) {
            $sansVentes = array_flip(self::ROLES_VENTE);
            $regles['parRole']       = array_diff_key($regles['parRole'], $sansVentes);
            $regles['moraleParRole'] = array_diff_key($regles['moraleParRole'], $sansVentes);
            $regles['parTypeActe']   = [];
            $regles['parLigne']      = [];
        }

        return $regles;
    }

    /** @return array<string, string> les pièces d'un jeu, catégorie ⇒ libellé */
    public static function jeuDePieces(string $jeu): array
    {
        return self::PIECES_REQUISES[$jeu] ?? [];
    }

    private static function reglesCompletes(): array
    {
        return [
            'jeux'          => self::piecesRequisesParCle(),
            'parRole'       => self::jeuParRole(),
            'moraleParRole' => self::jeuMoraleParRole(),
            // Ce que la représentation change aux pièces du **représenté** : le jeu de son titre
            // (procuration…) et ce qu'elle retire. Absent jusqu'au 2026-11-16 (retour R06) :
            // l'assistant de création ne pouvait pas demander la procuration d'une personne
            // représentée, que le serveur exigeait ensuite pour sortir d'Initialisation.
            'parMotif'      => collect(MotifRepresentation::cases())->mapWithKeys(fn (MotifRepresentation $m) => [
                $m->value => ['ajoute' => $m->jeuDePiecesDuTitre(), 'retire' => $m->piecesRetirees()],
            ])->all(),
            // Le rôle d'une personne qui en représente une autre. Servi plutôt que nommé en JS :
            // le résolveur ne doit porter aucun nom de rôle (PiecesRequisesParRoleTest).
            'roleRepresentant' => MotifRepresentation::ROLE,
            'selonQuestionnaire' => self::piecesSelonQuestionnaire(),
            'parTypeActe'        => self::PIECES_PAR_TYPE_ACTE,
            'parLigne'           => self::PIECES_PAR_LIGNE,
        ];
    }

    /**
     * Supprime la partie **et** ses pièces, fichiers compris.
     *
     * `pieces()` est un morphMany : aucune contrainte de clé étrangère ne l'accompagne, donc un
     * `delete()` nu laisse les `DocumentFichier`, leurs versions et les fichiers sur le disque.
     * PartieController::destroy() faisait le ménage, la resynchronisation du questionnaire non —
     * deux comportements pour le même geste. Les deux passent désormais par ici.
     */
    public function supprimerAvecPieces(): void
    {
        foreach ($this->pieces as $piece) {
            $piece->supprimerAvecFichiers();
        }

        $this->delete();
    }

    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function pieces()
    {
        return $this->morphMany(DocumentFichier::class, 'documentable')->orderBy('id');
    }

    /**
     * ⚠️ `mb_substr` et non `$w[0]` : voir User::getInitialesAttribute(). Indexer une chaîne
     * rend un octet, et la première lettre d'un nom accentué en occupe deux — les initiales
     * n'étaient alors plus de l'UTF-8 valide, et `json_encode()` faisait échouer toute la
     * réponse. Une partie nommée « Émile DIALLO » renvoyait un 500 sur la fiche dossier.
     */
    public function getInitialesAttribute(): string
    {
        return mb_strtoupper(
            collect(explode(' ', $this->nom ?? ''))
                ->map(fn ($mot) => mb_substr($mot, 0, 1))
                ->filter()
                ->take(2)
                ->join('')
        );
    }

    public static function piecesRequisesPour(string $role, string $typePersonne = 'physique'): array
    {
        if ($typePersonne === 'morale' && isset(self::jeuMoraleParRole()[$role])) {
            return self::PIECES_REQUISES[self::jeuMoraleParRole()[$role]] ?? [];
        }

        $jeu = self::JEU_PAR_ROLE[$role] ?? null;

        return $jeu ? (self::PIECES_REQUISES[$jeu] ?? []) : [];
    }

    public static function piecesRequisesParCle(): array
    {
        return self::PIECES_REQUISES;
    }

    /**
     * Les pièces attendues de **cette** personne, motif de représentation compris.
     *
     * Composition plutôt que nouveaux jeux complets : croiser rôle × type × motif ferait
     * 3 × 8 × 2 combinaisons à déclarer, quand l'ajout est en réalité additif.
     *
     *   pièces d'un représenté = jeu de base (rôle × type) + jeu du titre (motif)
     *   pièces d'un représentant = jeu `mandataire`, par son rôle
     *
     * Le motif `organique` **retire** `cni_representant` du jeu `associe_morale` : la CNI du
     * représentant légal est désormais réclamée au représentant lui-même, qui est une partie
     * du dossier avec sa propre checklist. La demander aux deux endroits ferait déposer deux
     * fois le même document. Les dossiers sans représentation déclarée gardent exactement le
     * comportement d'avant — aucune donnée n'est déplacée (voir devbook, décision #50).
     */
    public function piecesRequisesDefinition(): array
    {
        $requis = self::piecesRequisesPour($this->role ?? '', $this->type_personne ?? 'physique');

        if (in_array($this->role, self::ROLES_VENTE, true) && $this->dossier) {
            // Une vente ouverte avant le lot 3 n'a jamais eu à fournir ces pièces : la bloquer
            // aujourd'hui l'arrêterait en cours de route. Le titre de son représentant, lui, reste dû.
            $jeuDuBien = self::PIECES_PAR_TYPE_ACTE[$this->dossier->typeActe?->code][$this->role] ?? null;
            $requis = $this->dossier->pieces_vente_exigees
                ? $requis + ($jeuDuBien ? self::PIECES_REQUISES[$jeuDuBien] : []) + $this->piecesDeLaLigne()
                : [];
        }

        $conditions = self::piecesSelonQuestionnaire()[$this->role ?? ''] ?? [];
        $reponses   = $conditions === [] ? [] : LibellesQuestionnaires::avecCases(
            $this->dossier?->questionnaire?->donnees ?? [],
            $this->dossier?->typeActe?->code,
        );

        foreach ($conditions as $regle) {
            $repond = ($reponses[$regle['champ']] ?? null) === $regle['valeur'];
            if ($repond !== ($regle['sauf'] ?? false)) {
                $requis = array_diff_key($requis, array_flip($regle['retire']));
            }
        }

        $motif = $this->representation_motif;
        if (! $motif instanceof MotifRepresentation) {
            return $requis;
        }

        foreach ($motif->piecesRetirees() as $categorie) {
            unset($requis[$categorie]);
        }

        $jeuDuTitre = $motif->jeuDePiecesDuTitre();

        return $jeuDuTitre
            ? array_merge($requis, self::PIECES_REQUISES[$jeuDuTitre] ?? [])
            : $requis;
    }

    /**
     * Ce que cette ligne apporte pour les autres, voir PIECES_PAR_LIGNE.
     *
     * Une pièce **déjà déposée** reste chez qui la porte : changer d'administrateur ou réordonner les
     * héritiers ferait sinon redemander à l'un le jugement que l'autre a fourni.
     *
     * @return array<string, string>
     */
    private function piecesDeLaLigne(): array
    {
        $regles = self::PIECES_PAR_LIGNE[$this->dossier->typeActe?->code][$this->role] ?? [];
        if ($regles === []) {
            return [];
        }
        $lignes = array_filter((array) ($this->dossier->questionnaire?->donnees[$this->donnees_bloc] ?? []),
            fn ($l) => is_array($l) && SuccessionVente::cleNom($l['prenom_nom'] ?? null) !== '');
        $freres = $this->dossier->parties->where('role', $this->role);
        $pieces = [];

        foreach ($regles as $regle) {
            $groupe = array_keys($lignes);
            if (isset($regle['memes'])) {
                $valeur = SuccessionVente::cleNom($lignes[$this->donnees_index][$regle['memes']] ?? null);
                if (in_array($valeur, ['', SuccessionVente::cleNom($regle['sauf'])], true)) {
                    continue;
                }
                $groupe = array_keys(array_filter($lignes, fn (array $l) => SuccessionVente::cleNom($l[$regle['memes']] ?? null) === $valeur));
            }
            $designes = isset($regle['designe'])
                ? array_keys(array_filter($lignes, fn (array $l) => filter_var($l[$regle['designe']] ?? false, FILTER_VALIDATE_BOOLEAN))) : [];
            $attendu  = $designes[0] ?? $groupe[0] ?? null;

            foreach (self::PIECES_REQUISES[$regle['jeu']] as $categorie => $libelle) {
                $porteur = $freres->first(fn (Partie $p) => in_array($p->donnees_index, $groupe, true)
                    && $p->pieces->contains(fn (DocumentFichier $d) => $d->categorie === $categorie && $d->est_fourni));
                if ($porteur ? $porteur->is($this) : $attendu === $this->donnees_index) {
                    $pieces[$categorie] = $libelle;
                }
            }
        }

        return $pieces;
    }

    /**
     * Cette pièce bloque-t-elle l'avancement si elle manque ?
     *
     * Tout bloque, sauf ce dont l'étude n'a pas encore arrêté la nature (PIECES_A_CONFIRMER) et ce
     * qu'elle demande sans l'exiger (PIECES_FACULTATIVES). Lu par la checklist et par le contrôle d'étape, pour que les deux
     * disent la même chose.
     */
    public static function pieceEstBloquante(string $categorie): bool
    {
        return ! in_array($categorie, [...self::PIECES_A_CONFIRMER, ...self::PIECES_FACULTATIVES], true);
    }

    /**
     * Manque-t-il à cette personne une pièce qui empêche le dossier d'avancer ?
     *
     * Le prédicat vivait en double — `DossierStepService::erreursDeConstitution()`, qui décide,
     * et `DossierController::constitutionComplete()`, qui pilote le bouton « Avancer » de la
     * liste. Le devbook §9 nommait déjà cette divergence comme un point faible connu ; ajouter
     * la règle des pièces à confirmer aux deux copies l'aurait aggravée. Un seul détenteur.
     */
    public function aUnePieceBloquanteManquante(): bool
    {
        foreach ($this->piecesChecklist() as $item) {
            if (! $item['est_fourni'] && self::pieceEstBloquante($item['categorie'])) {
                return true;
            }
        }

        return false;
    }

    public function piecesChecklist(): array
    {
        $requis = $this->piecesRequisesDefinition();
        if (!$requis) {
            return [];
        }

        $existantes  = $this->pieces->whereIn('categorie', array_keys($requis))->keyBy('categorie');
        $reprenables = $this->piecesReprenables();

        return collect($requis)->map(fn ($label, $slug) => [
            'id'             => $existantes->get($slug)?->id,
            'categorie'      => $slug,
            'label'          => $label,
            'est_fourni'     => (bool) $existantes->get($slug)?->est_fourni,
            'aUnFichier'     => (bool) $existantes->get($slug)?->versionActuelle,
            'chemin_fichier' => $existantes->get($slug)?->versionActuelle?->chemin_fichier,
            'version'        => $existantes->get($slug)?->versionActuelle?->numero,
            // Pièce que cette même personne a déjà fournie dans un autre dossier — proposée à la
            // reprise plutôt que redemandée. `null` dès qu'elle est fournie ici.
            'reprise'        => $reprenables[$slug] ?? null,
            // Pièce dont l'étude n'a pas encore arrêté la nature : elle se dépose, mais son
            // absence ne bloque pas. L'écran doit le dire, sans quoi le clerc croirait à un
            // blocage muet.
            'a_confirmer'    => ! self::pieceEstBloquante($slug),
        ])->values()->all();
    }

    /**
     * Pièces requises **manquantes ici** que cette même personne a déjà fournies ailleurs.
     *
     * Signalé à l'usage : un dossier de modification réclamait CNI, certificat de résidence et
     * photos d'identité à un souscripteur qui les avait déjà déposées lors de la constitution de la
     * même société. Une pièce d'identité est un attribut de la **personne**, pas du dossier.
     *
     * Le rapprochement se fait sur `client_id` **exclusivement** : c'est le seul lien fiable entre
     * deux `Partie` (la fiche client est la source de vérité de l'identité — décision #33). Deux
     * homonymes ne sont pas la même personne, et une partie sans fiche client ne propose donc rien.
     *
     * La **date** accompagne chaque proposition : une pièce d'identité a une durée de validité, et
     * reprendre un scan de trois ans sans le voir serait pire que de le redemander.
     *
     * @return array<string, array{piece_id: int, dossier: string, date: ?string}> indexé par catégorie
     */
    public function piecesReprenables(): array
    {
        if (!$this->client_id) {
            return [];
        }

        $requis = $this->piecesRequisesDefinition();
        if (!$requis) {
            return [];
        }

        $dejaFournies = $this->pieces
            ->filter(fn (DocumentFichier $p) => $p->versionActuelle !== null)
            ->pluck('categorie')
            ->all();

        // Une procuration vaut pour un acte déterminé : la proposer depuis un autre dossier
        // ferait comparaître un mandataire sur un pouvoir qui ne couvre pas l'opération. Le
        // retrait se fait ici **et** dans reprendrePiece(), sinon la route
        // `parties.pieces.reprendre` offrirait le contournement.
        $manquantes = array_diff(array_keys($requis), $dejaFournies, self::PIECES_NON_REPRENABLES);
        if ($manquantes === []) {
            return [];
        }

        // `when` et non un `where` nu : une partie **pas encore enregistrée** (l'assistant de
        // création demande ce qui sera repris, retour R08) a un id nul, et `id != NULL` ne
        // retient aucune ligne en SQL — elle se serait vu répondre « rien à reprendre ».
        $autresParties = self::where('client_id', $this->client_id)
            ->when($this->exists, fn ($q) => $q->where('id', '!=', $this->id))
            ->with(['dossier:id,reference', 'pieces.versionActuelle'])
            ->get();

        $reprenables = [];

        foreach ($autresParties as $partie) {
            foreach ($partie->pieces as $piece) {
                if (!in_array($piece->categorie, $manquantes, true) || !$piece->versionActuelle) {
                    continue;
                }

                $date = $piece->versionActuelle->created_at;

                // La plus récente l'emporte : une pièce d'identité renouvelée doit primer sur
                // l'ancienne, sans quoi on proposerait de reprendre un document périmé.
                $connue = $reprenables[$piece->categorie] ?? null;
                if ($connue && $connue['_date'] !== null && $date !== null && $connue['_date']->gte($date)) {
                    continue;
                }

                $reprenables[$piece->categorie] = [
                    'piece_id' => $piece->id,
                    'dossier'  => $partie->dossier?->reference,
                    'date'     => $date?->format('d/m/Y'),
                    '_date'    => $date,
                ];
            }
        }

        return array_map(
            fn (array $r) => collect($r)->except('_date')->all(),
            $reprenables,
        );
    }

    /**
     * Reprend une pièce fournie ailleurs par la même personne, **en la copiant**.
     *
     * ⚠️ Copie et non référence. Un dossier notarial doit être physiquement complet — c'est ce que
     * l'inventaire de clôture atteste et ce que l'archive conserve. Et deux `DocumentFichier`
     * pointant sur le même chemin seraient un piège : `supprimerAvecFichiers()` effacerait le
     * fichier sous les pieds de l'autre dossier. `nouvelleVersion()` accepte pourtant une chaîne
     * (chemin déjà stocké), ce qui rendrait l'erreur facile à commettre.
     *
     * La version porte `source = 'reprise'`, aux côtés de `upload`, `genere`, `restauration` et
     * `signe_cachete` : l'historique doit dire d'où vient chaque fichier.
     */
    public function reprendrePiece(string $categorie, DocumentFichier $source): DocumentFichier
    {
        $version = $source->versionActuelle;
        $requis  = $this->piecesRequisesDefinition();

        if (!$version || !array_key_exists($categorie, $requis)
            || in_array($categorie, self::PIECES_NON_REPRENABLES, true)) {
            throw new \InvalidArgumentException("Pièce « {$categorie} » non reprenable pour cette personne.");
        }

        $piece = $this->pieces()->firstOrCreate(
            ['categorie' => $categorie],
            ['nom' => $requis[$categorie], 'est_requis' => true],
        );

        $extension = pathinfo($version->chemin_fichier, PATHINFO_EXTENSION);
        $numero    = ($piece->versions()->max('numero') ?? 0) + 1;
        $cible     = 'parties/' . $this->dossier->reference . '/'
            . Str::slug($this->nom . '-' . $categorie) . '_v' . $numero
            . ($extension ? '.' . $extension : '');

        Storage::disk('public')->copy($version->chemin_fichier, $cible);

        $piece->nouvelleVersion($cible, 'parties/' . $this->dossier->reference, [
            'source'        => 'reprise',
            'nom_original'  => $version->nom_original,
            'mime_type'     => $version->mime_type,
            'taille_octets' => $version->taille_octets,
        ]);

        return $piece->fresh();
    }
}
