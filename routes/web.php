<?php

use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClotureController;
use App\Http\Controllers\CourrierController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemandeController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DossierBrouillonController;
use App\Http\Controllers\DossierController;
use App\Http\Controllers\FactureController;
use App\Http\Controllers\FormaliteController;
use App\Http\Controllers\GedController;
use App\Http\Controllers\IntakeController;
use App\Http\Controllers\LieuController;
use App\Http\Controllers\ModeleActeController;
use App\Http\Controllers\ModeleCourrierController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PartieController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RevisionController;
use App\Http\Controllers\ParametresController;
use App\Http\Controllers\RepertoireController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SocieteController;
use App\Http\Controllers\TypeActeController;
use App\Http\Controllers\SocietePieceController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return redirect()->route('dashboard');
});

// Demande externe (lien client public, sans authentification) — le jeton
// lui-même est la capacité d'accès ; throttle pour limiter les abus.
// Préfixe /intake distinct de /demandes (routes internes) pour éviter toute
// collision d'URL entre le jeton public et l'id numérique de la demande.
Route::middleware('throttle:20,1')->prefix('intake/{token}')->name('intake.')->group(function () {
    Route::get('/', [IntakeController::class, 'show'])->name('show');
    Route::post('/ocr', [IntakeController::class, 'ocr'])->name('ocr');
    Route::post('/', [IntakeController::class, 'store'])->name('store');
});

Route::middleware(['auth', 'verified'])->group(function () {

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Notifications (cloche)
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{id}/lue', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/tout-lire', [NotificationController::class, 'markAllAsRead'])->name('notifications.readAll');

    // Dossiers (CRUD + actions workflow)
    Route::resource('dossiers', DossierController::class)->parameters(['dossiers' => 'dossier:reference']);
    Route::post('/dossiers/{dossier:reference}/avancer', [DossierController::class, 'avancer'])->name('dossiers.avancer');
    // « Ce dossier n'a pas abouti », et son contraire (décision #199).
    Route::post('/dossiers/{dossier:reference}/non-abouti', [DossierController::class, 'declarerNonAbouti'])->name('dossiers.non_abouti');
    Route::delete('/dossiers/{dossier:reference}/non-abouti', [DossierController::class, 'rouvrir'])->name('dossiers.rouvrir');
    Route::post('/dossiers/{dossier:reference}/generer-documents', [DossierController::class, 'genererDocuments'])->name('dossiers.generer_documents');
    // Module Vente : les documents se choisissent dossier par dossier, les quittances à la demande.
    Route::get('/dossiers/{dossier:reference}/champs-manquants', [DossierController::class, 'champsManquants'])->name('dossiers.champs_manquants');
    Route::patch('/dossiers/{dossier:reference}/documents-choisis', [DossierController::class, 'choisirDocument'])->name('dossiers.documents_choisis');
    Route::post('/dossiers/{dossier:reference}/quittances', [DossierController::class, 'produireQuittance'])->name('dossiers.quittances');
    Route::patch('/dossiers/{dossier:reference}/questionnaire', [DossierController::class, 'updateQuestionnaire'])->name('dossiers.questionnaire.update');
    Route::get('/dossiers/{dossier:reference}/fiche-recueil', [DossierController::class, 'telechargerFicheRecueil'])->name('dossiers.fiche_recueil');
    Route::post('/dossiers/{dossier:reference}/accord-client', [DossierController::class, 'televerserAccordClient'])->name('dossiers.accord_client.televerser');
    // Signature du questionnaire sur l'écran de l'étude (R23) — l'accord papier ci-dessus reste possible.
    Route::post('/dossiers/{dossier:reference}/accord-client/signer', [DossierController::class, 'signerAccordClient'])->name('dossiers.accord_client.signer');

    // Dates de signature : action à part, restreinte à l'étape Signature. Ces champs
    // étaient dans UpdateDossierRequest, donc modifiables et effaçables à toute étape.
    Route::post('/dossiers/{dossier:reference}/heritiers-mineurs/autoriser', [DossierController::class, 'autoriserMineurs'])->name('dossiers.mineurs.autoriser');
    Route::patch('/dossiers/{dossier:reference}/signatures', [DossierController::class, 'enregistrerSignatures'])->name('dossiers.signatures');

    // Clôture : vérification pièce par pièce de l'inventaire du dossier. Remplace la
    // configuration « documents obligatoires par type d'acte » (Paramètres > Clôture,
    // supprimée) — voir InventaireClotureService.
    Route::post('/dossiers/{dossier:reference}/cloture/verifications', [ClotureController::class, 'verifier'])->name('dossiers.cloture.verifier');
    Route::delete('/dossiers/{dossier:reference}/cloture/verifications', [ClotureController::class, 'retirerVerification'])->name('dossiers.cloture.retirer_verification');
    Route::post('/dossiers/{dossier:reference}/cloture/verifications/rubrique', [ClotureController::class, 'verifierRubrique'])->name('dossiers.cloture.verifier_rubrique');

    // Parties additionnelles (personnes non liées à un rôle du questionnaire)
    Route::delete('/parties/{partie}', [PartieController::class, 'destroy'])->name('parties.destroy');
    Route::post('/parties/{partie}/photo', [PartieController::class, 'uploaderPhoto'])->name('parties.photo');
    Route::post('/parties/{partie}/pieces', [PartieController::class, 'uploaderPiece'])->name('parties.pieces.store');
    Route::post('/parties/{partie}/pieces/{categorie}/televerser', [PartieController::class, 'televerserPieceRequise'])->name('parties.pieces.televerser_requise');
    // Reprise d'une pièce déjà fournie par la même personne (même `client_id`) dans un autre
    // dossier — déclarée avant la route paramétrée `{categorie}`, sinon « reprendre-tout » serait
    // pris pour une catégorie.
    Route::post('/parties/{partie}/pieces/reprendre-tout', [PartieController::class, 'reprendreTout'])->name('parties.pieces.reprendre_tout');
    Route::post('/parties/{partie}/pieces/{categorie}/reprendre', [PartieController::class, 'reprendrePiece'])->name('parties.pieces.reprendre');

    // Documents
    Route::post('/dossiers/{dossier:reference}/documents', [DocumentController::class, 'store'])->name('dossiers.documents.store');
    Route::post('/documents/{document}/update', [DocumentController::class, 'update'])->name('documents.update');
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');
    Route::get('/documents/{document}/download',   [DocumentController::class, 'download'])->name('documents.download');
    Route::get('/documents/{document}/preview',    [DocumentController::class, 'preview'])->name('documents.preview');
    // `regenerer` retiré le 2026-11-16 (retour R10) : régénérer écrasait une correction faite à la
    // main. Corriger un acte, c'est déposer sa version retravaillée (retour R19).
    // Récupérer une version antérieure : retiré le 2026-11-17, rouvert le 2026-12-30 — l'étude a perdu
    // des statuts corrigés, et une version rappelée n'est plus jamais refaite d'office.
    Route::post('/documents/{document}/restaurer', [DocumentController::class, 'restaurer'])->name('documents.restaurer');
    Route::post('/documents/{document}/verifier', [DocumentController::class, 'verifier'])->name('documents.verifier');
    Route::post('/documents/{document}/corriger', [DocumentController::class, 'corriger'])->name('documents.corriger');
    Route::post('/documents/{document}/confirmer-articles', [DocumentController::class, 'confirmerArticles'])->name('documents.confirmer_articles');
    Route::post('/documents/{document}/televerser-signe', [DocumentController::class, 'televerserSigne'])->name('documents.televerser_signe');

    // GED (vue transversale de tous les documents, tous dossiers confondus)
    Route::get('/ged', [GedController::class, 'index'])->name('ged.index');

    // Révisions
    Route::get('/revisions', [RevisionController::class, 'index'])->name('revisions.index');
    Route::get('/dossiers/{dossier:reference}/revision', [RevisionController::class, 'show'])->name('dossiers.revision');
    Route::put('/dossiers/{dossier:reference}/revision', [RevisionController::class, 'update'])->name('dossiers.revision.update');
    Route::post('/dossiers/{dossier:reference}/revision/valider', [RevisionController::class, 'valider'])->name('dossiers.revision.valider');
    Route::post('/dossiers/{dossier:reference}/revision/renvoyer', [RevisionController::class, 'renvoyer'])->name('dossiers.revision.renvoyer');

    // Formalités
    Route::get('/formalites', [FormaliteController::class, 'index'])->name('formalites.index');
    Route::get('/formalites/export.csv', [FormaliteController::class, 'exportCsv'])->name('formalites.export');
    Route::post('/dossiers/{dossier:reference}/formalites', [FormaliteController::class, 'store'])->name('dossiers.formalites.store');
    Route::patch('/formalites/{formalite}', [FormaliteController::class, 'update'])->name('formalites.update');
    Route::post('/formalites/{formalite}/deposer', [FormaliteController::class, 'deposer'])->name('formalites.deposer');
    Route::post('/formalites/{formalite}/retour', [FormaliteController::class, 'retour'])->name('formalites.retour');
    Route::get('/formalites/{formalite}/autres-retards', [FormaliteController::class, 'autresRetardsMemeOrganisme'])->name('formalites.autresRetards');
    Route::post('/formalites/pieces/{piece}/televerser', [FormaliteController::class, 'televerserPiece'])->name('formalites.pieces.televerser');
    Route::get('/formalites/pieces/{piece}/telecharger', [FormaliteController::class, 'telechargerPiece'])->name('formalites.pieces.telecharger');
    Route::delete('/formalites/{formalite}', [FormaliteController::class, 'destroy'])->name('formalites.destroy');

    // Facturation
    Route::get('/facturation', [FactureController::class, 'index'])->name('facturation.index');
    // Comptabilité des dossiers (2026-11-23) : versements aux organismes, et vue d'ensemble.
    Route::post('/dossiers/{dossier:reference}/decaissements', [\App\Http\Controllers\DecaissementController::class, 'store'])->name('dossiers.decaissements.store');
    Route::patch('/decaissements/{decaissement}', [\App\Http\Controllers\DecaissementController::class, 'update'])->name('decaissements.update');
    Route::delete('/decaissements/{decaissement}', [\App\Http\Controllers\DecaissementController::class, 'destroy'])->name('decaissements.destroy');
    // Suivi d'une vente (module Vente, lot 5) : prix payé au vendeur, libération des lieux, dépôt foncier.
    Route::post('/dossiers/{dossier:reference}/versements-prix', [\App\Http\Controllers\SuiviVenteController::class, 'enregistrerVersement'])->name('dossiers.versements_prix.store');
    Route::patch('/versements-prix/{versement}', [\App\Http\Controllers\SuiviVenteController::class, 'corrigerVersement'])->name('versements_prix.update');
    Route::delete('/versements-prix/{versement}', [\App\Http\Controllers\SuiviVenteController::class, 'supprimerVersement'])->name('versements_prix.destroy');
    Route::patch('/dossiers/{dossier:reference}/liberation', [\App\Http\Controllers\SuiviVenteController::class, 'constaterLiberation'])->name('dossiers.liberation');
    Route::patch('/dossiers/{dossier:reference}/depot-foncier', [\App\Http\Controllers\SuiviVenteController::class, 'enregistrerDepot'])->name('dossiers.depot_foncier');
    Route::get('/comptabilite', [\App\Http\Controllers\ComptabiliteController::class, 'index'])->name('comptabilite.index');
    Route::get('/comptabilite/export.csv', [\App\Http\Controllers\ComptabiliteController::class, 'export'])->name('comptabilite.export');
    Route::post('/dossiers/{dossier:reference}/paiements', [FactureController::class, 'enregistrerPaiement'])->name('dossiers.paiements.store');
    Route::patch('/paiements/{paiement}', [FactureController::class, 'updatePaiement'])->name('paiements.update');
    Route::delete('/paiements/{paiement}', [FactureController::class, 'destroyPaiement'])->name('paiements.destroy');
    Route::post('/paiements/{paiement}/recu', [FactureController::class, 'genererRecu'])->name('paiements.recu.generer');
    Route::get('/recus/{recu}/telecharger', [FactureController::class, 'telechargerRecu'])->name('recus.telecharger');
    Route::get('/recus/{recu}/apercu', [FactureController::class, 'apercuRecu'])->name('recus.apercu');
    // La note de frais en PDF, rendue en mémoire — voir FacturePdfService.
    Route::get('/factures/{facture}/telecharger', [FactureController::class, 'telechargerPdf'])->name('factures.telecharger');
    // Proforma → facture émise (R20), et en-tête modifiable : date et expéditeur (R11).
    // Ventes : le classeur de l'étude rempli, et une ligne facultative de la grille (lot 6).
    Route::get('/factures/{facture}/excel', [FactureController::class, 'telechargerExcel'])->name('factures.excel');
    Route::post('/factures/{facture}/facultatives/{bareme}', [FactureController::class, 'ajouterFacultative'])->name('factures.facultatives.store');
    Route::post('/factures/{facture}/emettre', [FactureController::class, 'emettre'])->name('factures.emettre');
    Route::patch('/factures/{facture}/entete', [FactureController::class, 'updateEntete'])->name('factures.entete');
    Route::post('/factures/{facture}/lignes', [FactureController::class, 'storeLigne'])->name('factures.lignes.store');
    // Reconstruire la note depuis les barèmes (2026-12-08). Refusée si la note est émise ou
    // porte un paiement — le service le dit lui-même. Remises, en-tête et lignes saisies à la
    // main sont conservés : voir FactureController::recalculer().
    Route::post('/dossiers/{dossier:reference}/facture/recalculer', [FactureController::class, 'recalculer'])->name('dossiers.facture.recalculer');
    Route::patch('/lignes/{ligne}', [FactureController::class, 'updateLigne'])->name('lignes.update');
    // Monter / descendre une ligne d'un rang sur la note. Une direction, pas une liste
    // réordonnée : l'échange se décide côté serveur (voir FactureController::deplacerLigne).
    Route::patch('/lignes/{ligne}/deplacer', [FactureController::class, 'deplacerLigne'])->name('lignes.deplacer');
    Route::delete('/lignes/{ligne}', [FactureController::class, 'destroyLigne'])->name('lignes.destroy');

    // Demandes externes (générer un lien, consulter, convertir en dossier)
    Route::get('/demandes', [DemandeController::class, 'index'])->name('demandes.index');
    Route::post('/demandes', [DemandeController::class, 'store'])->name('demandes.store');
    Route::get('/demandes/{demande}', [DemandeController::class, 'show'])->name('demandes.show');
    Route::get('/demandes/{demande}/scan', [DemandeController::class, 'scan'])->name('demandes.scan');
    Route::post('/demandes/{demande}/convertir', [DemandeController::class, 'convertir'])->name('demandes.convertir');
    Route::delete('/demandes/{demande}', [DemandeController::class, 'destroy'])->name('demandes.destroy');

    // Recherche globale
    Route::get('/search', [SearchController::class, 'index'])->name('search');

    // Répertoire (Module 9)
    Route::get('/repertoire', [RepertoireController::class, 'index'])->name('repertoire.index');
    Route::get('/repertoire/autocomplete', [RepertoireController::class, 'autocomplete'])->name('repertoire.autocomplete');

    // Anniversaires Clients
    Route::get('/anniversaires', [\App\Http\Controllers\AnniversaireController::class, 'index'])->name('anniversaires.index');
    // Bascule : une seule route pour marquer et demarquer — le bouton a deux etats, pas
    // l'ecran deux appels a choisir.
    Route::post('/anniversaires/{client}/souhait', [\App\Http\Controllers\AnniversaireController::class, 'basculer'])
        ->name('anniversaires.souhait');

    // Brouillons de l'assistant de création de dossier (saisie inachevée, propre à
    // son auteur — pas un Dossier, pour ne pas consommer de référence notariale)
    Route::post('/dossiers/brouillons', [DossierBrouillonController::class, 'store'])->name('dossiers.brouillons.store');
    Route::delete('/dossiers/brouillons/{brouillon}', [DossierBrouillonController::class, 'destroy'])->name('dossiers.brouillons.destroy');

    // Clients (recherche/création rapide depuis le questionnaire de dossier)
    Route::get('/clients/autocomplete', [ClientController::class, 'autocomplete'])->name('clients.autocomplete');
    // Pièces que ce client a déjà fournies ailleurs et qui seront reprises à la création (R08).
    Route::get('/clients/{client}/pieces-reprenables', [ClientController::class, 'piecesReprenables'])->name('clients.pieces_reprenables');
    Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
    // Correction d'une fiche : répercute l'identité sur les dossiers non clôturés
    // qui la référencent (voir ClientProjectionService).
    Route::patch('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');

    // Sociétés (registre : recherche/création depuis l'assistant, notamment pour ouvrir
    // un dossier de modification sur une société déjà constituée par l'étude).
    // Pas de destroy : supprimer une fiche référencée casserait la projection `soc.*` des
    // dossiers qui s'en servent — une société hors périmètre est désactivée.
    // Aperçu des actes qu'une procédure produira, avant que le dossier existe — alimente le
    // récapitulatif de l'assistant, qui annonçait jusqu'ici autre chose que ce qui serait généré.
    Route::get('/types-actes/{typeActe}/actes-prevus', [TypeActeController::class, 'actesPrevus'])->name('types_actes.actes_prevus');

    // Référentiel des lieux — alimente la cascade ville → commune → quartier des formulaires.
    // Sous authentification : le formulaire public d'intake reçoit le référentiel dans ses props,
    // pour qu'aucune écriture ne soit atteignable sans être connecté.
    // Le référentiel **entier** en une réponse : la cascade se résolvait auparavant par un
    // appel par niveau et par champ — jusqu'à 18 requêtes sur un questionnaire de modification.
    Route::get('/lieux/referentiel', [LieuController::class, 'referentiel'])->name('lieux.referentiel');
    Route::post('/lieux', [LieuController::class, 'store'])->name('lieux.store');

    // Registre des sociétés — la page où l'étude suit ses liquidations.
    Route::get('/societes', [SocieteController::class, 'index'])->name('societes.index');
    Route::get('/societes/autocomplete', [SocieteController::class, 'autocomplete'])->name('societes.autocomplete');
    // Déclarée AVANT `/societes/{societe}` : sans quoi « pieces » serait pris pour un identifiant.
    Route::delete('/societes/pieces/{piece}', [SocietePieceController::class, 'destroy'])->name('societes.pieces.destroy');
    Route::get('/societes/{societe}', [SocieteController::class, 'show'])->name('societes.show');
    // La fiche (page Inertia) et `show` (JSON pour le selecteur de l'assistant) servent la
    // meme societe sous deux formes : le segment supplementaire les separe sans ambiguite.
    Route::get('/societes/{societe}/fiche', [SocieteController::class, 'fiche'])->name('societes.fiche');
    Route::post('/societes', [SocieteController::class, 'store'])->name('societes.store');
    Route::patch('/societes/{societe}', [SocieteController::class, 'update'])->name('societes.update');
    // Seule transition de cycle de vie qui ne soit pas automatique : la radiation n'est
    // prouvée que par la pièce du greffe, qu'aucune étape de dossier ne constate.
    Route::patch('/societes/{societe}/radiation', [SocieteController::class, 'radier'])->name('societes.radier');
    // Dossier constitutif d'une société que l'étude n'a pas constituée : statuts en vigueur, RCCM…
    // Rattaché à la société et non à un dossier — réutilisé par chacune de ses modifications.
    Route::post('/societes/{societe}/pieces/{categorie}', [SocietePieceController::class, 'televerser'])->name('societes.pieces.televerser');

    // Modèles d'actes
    Route::get('/modeles', [ModeleActeController::class, 'index'])->name('modeles.index');
    Route::post('/modeles', [ModeleActeController::class, 'store'])->name('modeles.store');
    Route::post('/modeles/{modele}/dupliquer', [ModeleActeController::class, 'dupliquer'])->name('modeles.dupliquer');
    Route::patch('/modeles/{modele}', [ModeleActeController::class, 'update'])->name('modeles.update');
    Route::delete('/modeles/{modele}', [ModeleActeController::class, 'destroy'])->name('modeles.destroy');

    // Modèles de courriers (lettres de transmission — étape Expédition)
    Route::post('/modeles-courriers', [ModeleCourrierController::class, 'store'])->name('modeles_courriers.store');
    Route::post('/modeles-courriers/{modeleCourrier}/dupliquer', [ModeleCourrierController::class, 'dupliquer'])->name('modeles_courriers.dupliquer');
    Route::patch('/modeles-courriers/{modeleCourrier}', [ModeleCourrierController::class, 'update'])->name('modeles_courriers.update');
    Route::delete('/modeles-courriers/{modeleCourrier}', [ModeleCourrierController::class, 'destroy'])->name('modeles_courriers.destroy');

    // Courriers
    Route::get('/courriers', [CourrierController::class, 'index'])->name('courriers.index');
    Route::post('/courriers', [CourrierController::class, 'store'])->name('courriers.store');
    Route::patch('/courriers/{courrier}', [CourrierController::class, 'update'])->name('courriers.update');
    Route::post('/courriers/{courrier}/envoyer', [CourrierController::class, 'envoyer'])->name('courriers.envoyer');
    Route::delete('/courriers/{courrier}', [CourrierController::class, 'destroy'])->name('courriers.destroy');
    Route::get('/courriers/{courrier}/download', [CourrierController::class, 'download'])->name('courriers.download');
    Route::get('/courriers/{courrier}/preview',  [CourrierController::class, 'preview'])->name('courriers.preview');
    Route::post('/dossiers/{dossier:reference}/courriers/generer', [CourrierController::class, 'genererDepuisModele'])->name('dossiers.courriers.generer');
    Route::post('/courriers/{courrier}/televerser-signe', [CourrierController::class, 'televerserSigne'])->name('courriers.televerser_signe');

    // Paramètres (Module 10 - admin only)
    Route::middleware('role:administrateur')->prefix('parametres')->name('parametres.')->group(function () {
        Route::get('/', [ParametresController::class, 'index'])->name('index');
        Route::get('/utilisateurs', [ParametresController::class, 'utilisateurs'])->name('utilisateurs');
        Route::post('/utilisateurs', [ParametresController::class, 'storeUtilisateur'])->name('utilisateurs.store');
        Route::patch('/utilisateurs/{user}', [ParametresController::class, 'updateUtilisateur'])->name('utilisateurs.update');
        Route::get('/types-actes', [ParametresController::class, 'typesActes'])->name('types_actes');
        Route::post('/types-actes', [ParametresController::class, 'storeTypeActe'])->name('types_actes.store');
        Route::patch('/types-actes/{typeActe}', [ParametresController::class, 'updateTypeActe'])->name('types_actes.update');
        // Documents attendus par procédure — configuration effective de l'étude, seedée depuis la
        // référence du CR de juillet 2026 et réinitialisable à tout moment.
        Route::patch('/types-actes/{typeActe}/documents-attendus', [ParametresController::class, 'updateDocumentsAttendus'])->name('documents_attendus.update');
        Route::post('/types-actes/{typeActe}/documents-attendus/reinitialiser', [ParametresController::class, 'reinitialiserDocumentsAttendus'])->name('documents_attendus.reinitialiser');
        // Catalogue des opérations sur les sociétés (addendum v1.2 § 5) — second onglet du même
        // écran. Même motif que les documents attendus : la règle de référence est dans l'enum,
        // sa copie réglable en base, et le bouton « Réinitialiser » rejoue le semis.
        //
        // ⚠️ Pas de `prefix('types-actes/{typeActe}')` : une opération appartient à un **code**
        // de type d'acte (`SOC-MOD`), pas à une ligne de `types_actes`. L'imbriquer aurait
        // imposé un identifiant que le catalogue ne porte pas.
        Route::patch('/operations-societe/{operation}', [ParametresController::class, 'updateOperationSociete'])->name('operations_societe.update');
        Route::post('/operations-societe/{operation}/reinitialiser', [ParametresController::class, 'reinitialiserOperationSociete'])->name('operations_societe.reinitialiser');
        // Référentiel des lieux : correction et validation des lieux amorcés au seeder.
        Route::get('/lieux', [ParametresController::class, 'lieux'])->name('lieux');
        // ⚠️ **Avant** `/lieux/{lieu}` : déclarée après, « valider » serait pris pour un
        // identifiant de lieu et la route répondrait 404.
        Route::patch('/lieux/valider', [ParametresController::class, 'validerLieux'])->name('lieux.valider');
        Route::patch('/lieux/{lieu}', [ParametresController::class, 'updateLieu'])->name('lieux.update');
        // Suppression possible seulement pour un lieu non référencé — voir Lieu::estSupprimable().
        Route::delete('/lieux/{lieu}', [ParametresController::class, 'destroyLieu'])->name('lieux.destroy');
        Route::get('/baremes', [ParametresController::class, 'baremes'])->name('baremes');
        Route::post('/baremes', [ParametresController::class, 'storeBareme'])->name('baremes.store');
        Route::patch('/baremes/{bareme}', [ParametresController::class, 'updateBareme'])->name('baremes.update');
        Route::patch('/baremes/{bareme}/deplacer', [ParametresController::class, 'deplacerBareme'])->name('baremes.deplacer');
        Route::delete('/baremes/{bareme}', [ParametresController::class, 'destroyBareme'])->name('baremes.destroy');
        // Les routes /cloture et /cloture/bulk ont été supprimées le 2026-08-04 :
        // l'inventaire de clôture est désormais dérivé du workflow, il n'y a plus rien à
        // configurer par type d'acte (voir InventaireClotureService).
        Route::get('/apparence', [ParametresController::class, 'apparence'])->name('apparence');
        Route::post('/apparence', [ParametresController::class, 'updateApparence'])->name('apparence.update');
        Route::post('/apparence/logo', [ParametresController::class, 'uploadLogo'])->name('apparence.logo');
        Route::delete('/apparence/logo', [ParametresController::class, 'deleteLogo'])->name('apparence.logo.delete');
        Route::get('/securite', [ParametresController::class, 'securite'])->name('securite');
        Route::post('/securite', [ParametresController::class, 'updateSecurite'])->name('securite.update');
        Route::post('/ventes', [ParametresController::class, 'updateVentes'])->name('ventes.update');
        Route::post('/defauts', [ParametresController::class, 'updateDefauts'])->name('defauts.update');
        // Comptes bancaires de l'étude, imprimés sur la facture selon la banque choisie (2026-11-20).
        // Pas de suppression : une facture remise cite le compte — on le désactive.
        Route::post('/comptes-bancaires', [ParametresController::class, 'storeCompteBancaire'])->name('comptes_bancaires.store');
        Route::patch('/comptes-bancaires/{compteBancaire}', [ParametresController::class, 'updateCompteBancaire'])->name('comptes_bancaires.update');
    });

    // Profil
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::delete('/profile/trusted-devices/{trustedDevice}', [ProfileController::class, 'revokeTrustedDevice'])->name('profile.trusted-devices.revoke');
});

require __DIR__.'/auth.php';
