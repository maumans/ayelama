import React, { useState, useRef, useEffect, useMemo } from "react";
import DocumentsVente from '@/Components/Dossiers/DocumentsVente';
import ChampsManquantsVente from '@/Components/Dossiers/ChampsManquantsVente';
import { Head, Link, router, usePage } from "@inertiajs/react";
import { motion, AnimatePresence } from "framer-motion";
import {
    Ban,
    Check,
    Clock,
    AlertTriangle,
    FileText,
    FilePen,
    FilePlus,
    Download,
    Eye,
    Building,
    Send,
    ClipboardCheck,
    Phone,
    MapPin,
    ArrowRight,
    CheckCircle2,
    Plus,
    Trash2,
    Upload,
    PenSquare,
    X,
    MailCheck,
    CheckCheck,
    Square,
    Pencil,
    Stamp,
    RefreshCw,
    Zap,
    XCircle,
    Shield,
    Mail,
    Lock,
    Banknote,
    Wallet,
    Receipt,
    History,
    Users,
    Info,
    FileSignature,
    CalendarDays,
    Building2,
    CopyCheck,
    AlertCircle,
    ArrowUp,
    ArrowDown,
} from "lucide-react";
import {
    STATUT_META as FORMALITE_STATUT_META,
    organismeBadgeClass,
    organismeShortLabel,
} from "@/data/formaliteStatuts";
import { STATUT_META as REVISION_STATUT_META } from "@/data/revisionStatuts";
import { ETAPE_META, ETAPE_ORDER } from "@/data/etapeMeta";
import ChampsVides from "@/Components/ChampsVides";
import { ModalDepotFormalite } from "@/Components/Formalites/ModalDepotFormalite";
import { ModalRetourFormalite } from "@/Components/Formalites/ModalRetourFormalite";
import { PieceGedRow } from "@/Components/Formalites/PieceGedRow";
import { PieceStagedRow } from "@/Components/ui/PieceStagedRow";
import { ModalEnregistrerPaiement } from "@/Components/Facturation/ModalEnregistrerPaiement";
import { SituationFinanciereCard, VersementsCard } from "@/Components/Facturation/ComptabiliteDossier";
import { ModalLigneFacture } from "@/Components/Facturation/ModalLigneFacture";
import {
    QUESTIONNAIRES,
    TYPE_ACTE_CODE_MAP,
    getVisibleFields,
    purgerChampsInvisibles,
    libelleRepresentant,
    MOTIF_REPRESENTATION_PAR_LIBELLE,
} from "@/data/questionnaires";
import {
    ChampQuestionnaire,
    classesChamp,
} from "@/Components/Questionnaire/ChampQuestionnaire";
import {
    ancreSection,
    blocantsEtape,
    motifsParChamp,
} from "@/lib/blocantsEtape";
import { BlocantsPanel } from "@/Components/Dossiers/BlocantsPanel";
import { HeritiersMineurs } from "@/Components/Dossiers/HeritiersMineurs";
import { AlertesVente, DepotFoncierCard, PrixVenteTab } from "@/Components/Dossiers/SuiviVente";
import { LignesFacultatives, PlusValueIndicative } from "@/Components/Facturation/FactureVente";
import { RepeatableGroup } from "@/Components/ui/RepeatableGroup";
import { DateField } from "@/components/ui/date-field";
import { ModalEnvoiCourrier } from "@/Components/Courriers/ModalEnvoiCourrier";
import { ModalNouveauClient } from "@/Components/ModalNouveauClient";
import { ClientRoleSection } from "@/Components/ui/client-role-section";
import { ClientPicker } from "@/Components/ui/client-picker";
import { ChoixMultiple } from "@/Components/ui/choix-multiple";
import { tableExclusionsModification } from "@/lib/exclusionsChoix";
import { optionsMasquees, selonForme } from "@/lib/vocabulaireSociete";
import { nommerChamps } from "@/lib/champsVides";
import { PiecesConstitutivesCard } from "@/Components/Societes/PiecesConstitutivesCard";
import {
    AccordClientCard,
    ANCRE_ACCORD_CLIENT,
} from "@/Components/Dossiers/AccordClientCard";
import { ClotureTab } from "@/Components/Dossiers/ClotureTab";
import { ModalNonAbouti } from "@/Components/Dossiers/ModalNonAbouti";

/** Ancre DOM de la carte « Parties & pièces » (onglet Informations). */
const ANCRE_PIECES_PARTIES = "pieces-parties";
import {
    mapClientToPrefixedFields,
    estChampIdentite,
    identiteMasquee,
    personneDuChamp,
} from "@/lib/clientFields";
import {
    groupFieldsBySection,
    initialClientLinks,
    saisieLibreInitiale,
    attachPartieIds,
    buildPartiesPayload,
    getManagedClientRoles,
    roleRepresentant,
    champsDuRole,
    candidatsDuRegistre,
    optionsDynamiques,
    personnesDesignees,
    natureDuRole,
    amorceDeFiche,
    interditsPourRepresentant,
    valeursDuRegistrePour,
    reappliquerFiche,
    remplacerFicheDansLiens,
    manquantsPourFiche,
} from "@/lib/partiesPayload";
import {
    capitauxApresModification,
    CHAMPS_SOURCES_VALEUR_NOMINALE,
    valeurNominaleCalculee,
    appliquerCalculs,
    CHAMPS_SOURCES_CAPITAL,
    pourcentagesRepartition,
    partsProjetees,
} from "@/lib/calculsSociete";
import { piecesRequisesPour } from "@/lib/piecesRequises";
import {
    apresRetraitLigne,
    sansLigne,
    sansGroupe,
    transformerGroupes,
    groupeRepresentant,
} from "@/lib/piecesStagees";
import { isoDateToFR, frDateToISO } from "@/lib/dates";
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogFooter,
} from "@/components/ui/dialog";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import { Checkbox } from "@/components/ui/checkbox";
import AppLayout from "@/Layouts/AppLayout";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "@/components/ui/tabs";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Separator } from "@/components/ui/separator";
import { Progress } from "@/components/ui/progress";
import { cn } from "@/lib/utils";
import { notifyValidationError } from "@/lib/toast";
import {
    useBrouillonLocal,
    dateEtHeure,
    heureCourte,
} from "@/lib/enregistrementAutomatique";
import { telechargerFichier } from "@/lib/telechargement";
import {
    ApercuSousLigne,
    useApercuEnLigne,
} from "@/Components/documents/ApercuSousLigne";

const docStatutConfig = {
    a_editer: {
        label: "À éditer",
        color: "text-slate-500 bg-slate-50 border-slate-200",
    },
    edite: {
        label: "Édité",
        color: "text-blue-600 bg-blue-50 border-blue-200",
    },
};

// Le vocabulaire des types de document n'est plus recopié ici : le serveur sert `typeDocLabel`
// avec chaque document (voir HasTypeDocumentLabel, seule référence). Les copies locales avaient
// divergé — les quatre types de la modification statutaire y manquaient, et leur slug brut
// s'affichait à l'écran.

// ── Modal : modifier les infos générales du dossier ─────────────────────────

/**
 * Options d'une liste d'assignation, **personne actuellement assignée comprise**.
 *
 * Constaté le 2026-11-18 en production : l'en-tête nommait le notaire du dossier, la liste
 * « Notaire » affichait « Aucun ». La liste ne sert que les comptes actifs portant le rôle ;
 * quand l'assigné n'y figure pas, un `<select>` contrôlé dont la valeur n'a pas d'option
 * affiche la première — « Aucun » — tout en gardant l'identifiant. L'écran mentait, et
 * toucher la liste puis enregistrer désassignait réellement.
 */
function optionsAssignation(liste, actuel) {
    const options = liste ?? [];
    if (!actuel?.id || options.some((u) => String(u.id) === String(actuel.id))) return options;
    return [...options, { id: actuel.id, name: `${actuel.name} (hors liste)` }];
}

function ModalEditDossier({
    open,
    onClose,
    dossier,
    reviseurs,
    formalistes,
    notaires,
    canReassigner,
    canModifierObjet,
}) {
    // Fiche entière et non un simple id : le sélecteur affiche le nom, la pièce et la
    // résidence pour qu'on vérifie d'un coup d'œil qu'on désigne la bonne personne.
    const [clientPrincipal, setClientPrincipal] = useState(
        dossier.clientPrincipal ?? null,
    );
    const [editionFiche, setEditionFiche] = useState(false);

    const [form, setForm] = useState({
        objet: dossier.objet ?? "",
        echeance: dossier.echeance ?? "",
        urgent: dossier.urgent ?? false,
        est_test: dossier.est_test ?? false,
        notes: dossier.notes ?? "",
        notaire_id: dossier.notaire?.id ?? "",
        reviseur_id: dossier.reviseur?.id ?? "",
        formaliste_id: dossier.formaliste?.id ?? "",
    });

    useEffect(() => {
        if (open) {
            setClientPrincipal(dossier.clientPrincipal ?? null);
            setForm({
                objet: dossier.objet ?? "",
                echeance: dossier.echeance ?? "",
                urgent: dossier.urgent ?? false,
                est_test: dossier.est_test ?? false,
                notes: dossier.notes ?? "",
                notaire_id: dossier.notaire?.id ?? "",
                reviseur_id: dossier.reviseur?.id ?? "",
                formaliste_id: dossier.formaliste?.id ?? "",
            });
        }
    }, [open]);

    const f = (k) => (e) => setForm((p) => ({ ...p, [k]: e.target.value }));

    const submit = (e) => {
        e.preventDefault();
        router.patch(
            `/dossiers/${dossier.reference}`,
            {
                // Objet figé après l'Édition (DossierPolicy::modifierObjet) : le serveur le
                // refuse, on ne l'envoie donc pas. La valeur n'est plus saisie du tout : elle se
                // déduit du questionnaire (FacturationService::assiette).
                ...(canModifierObjet ? { objet: form.objet } : {}),
                // Détacher la fiche renvoie `null` : le serveur retombe alors sur
                // l'heuristique des rôles, comme avant le 2026-11-26.
                client_principal_id: clientPrincipal?.id ?? null,
                echeance: form.echeance || null,
                urgent: form.urgent,
                est_test: form.est_test,
                notes: form.notes || null,
                notaire_id: form.notaire_id || null,
                reviseur_id: form.reviseur_id || null,
                formaliste_id: form.formaliste_id || null,
            },
            { onSuccess: () => onClose(), onError: notifyValidationError },
        );
    };

    return (
        <>
        <Dialog open={open} onOpenChange={onClose}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {canModifierObjet
                            ? "Modifier le dossier"
                            : "Suivi du dossier"}
                    </DialogTitle>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4 pt-1">
                    {canModifierObjet ? (
                        <div className="space-y-1.5">
                            <Label>
                                Objet du dossier{" "}
                                <span className="text-danger">*</span>
                            </Label>
                            <textarea
                                value={form.objet}
                                onChange={f("objet")}
                                required
                                rows={2}
                                className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-seal resize-none"
                            />
                        </div>
                    ) : (
                        <div className="flex items-start gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5 text-xs text-slate-600">
                            <Lock className="mt-0.5 h-3.5 w-3.5 shrink-0 text-slate-400" />
                            <span>
                                L'objet est figé depuis la certification : le
                                répertoire et la note de frais le reprennent.
                                Restent modifiables le suivi et les assignations.
                            </span>
                        </div>
                    )}
                    {/* Le client qui commande le dossier. Se corrige à toute étape, même objet
                        figé : ce n'est pas une donnée de l'acte, personne n'y comparaît, aucun
                        acte déjà produit n'en dépend — seuls le reçu de paiement, la liste des
                        certifications, les balises des factures et des formalités et le
                        signataire proposé de l'accord le reprennent.

                        Pas de « Créer une fiche » ici : une fiche se crée depuis le Répertoire ou
                        à la création du dossier. « Modifier la fiche » y est en revanche, comme
                        dans les cartes de rôle — corriger une pièce d'identité périmée ne doit pas
                        obliger à quitter le dossier. La modale de fiche est rendue **à côté** de
                        celle-ci, et non dedans : c'est le montage déjà employé par le modal du
                        questionnaire plus bas. */}
                    <div className="space-y-1.5">
                        <Label>Client du dossier</Label>
                        <ClientPicker
                            nature="les_deux"
                            linked={clientPrincipal}
                            onSelect={setClientPrincipal}
                            onUnlink={() => setClientPrincipal(null)}
                            onEditClient={() => setEditionFiche(true)}
                        />
                        {!clientPrincipal && (
                            <p className="text-xs text-slate-500">
                                Non renseigné — le dossier porte le nom de la première partie à
                                l'acte{dossier.clientPrincipalLabel ? ` (${dossier.clientPrincipalLabel})` : ""}.
                            </p>
                        )}
                    </div>
                    {/* « Valeur (GNF) » retiré le 2026-11-18 : la création ne la saisit plus, et
                        l'assiette réelle (capital, prix, loyers) se déduit du questionnaire. Le
                        champ affichait « 0 » sur tout dossier récent, et ce qu'on y tapait ne
                        servait que de repli. */}
                    <div className="grid grid-cols-2 gap-3">
                        <div className="space-y-1.5">
                            <Label>Échéance</Label>
                            <DateField
                                value={isoDateToFR(form.echeance)}
                                onValueChange={(val) =>
                                    setForm((p) => ({
                                        ...p,
                                        echeance: frDateToISO(val),
                                    }))
                                }
                            />
                        </div>
                    </div>
                    <label className="flex items-center gap-2.5 text-sm text-slate-700 cursor-pointer w-fit">
                        <Checkbox
                            checked={form.urgent}
                            onCheckedChange={(checked) =>
                                setForm((p) => ({
                                    ...p,
                                    urgent: checked === true,
                                }))
                            }
                        />
                        Dossier urgent
                    </label>
                    <label className="flex items-start gap-2.5 text-sm text-slate-700 cursor-pointer">
                        <Checkbox
                            className="mt-0.5"
                            checked={form.est_test}
                            onCheckedChange={(checked) =>
                                setForm((p) => ({
                                    ...p,
                                    est_test: checked === true,
                                }))
                            }
                        />
                        <span>
                            Dossier de test
                            <span className="block text-xs text-slate-500">
                                Ses prochains actes, factures et courriers
                                portent « TEST » et ne prennent aucun numéro de
                                l'étude. Les numéros déjà donnés restent.
                            </span>
                        </span>
                    </label>
                    {canReassigner && (
                        <>
                            <div className="space-y-1.5">
                                <Label>Notaire</Label>
                                <select
                                    value={form.notaire_id}
                                    onChange={f("notaire_id")}
                                    className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-seal"
                                >
                                    <option value="">Aucun</option>
                                    {optionsAssignation(notaires, dossier.notaire).map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label>Certificateur</Label>
                                <select
                                    value={form.reviseur_id}
                                    onChange={f("reviseur_id")}
                                    className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-seal"
                                >
                                    <option value="">Aucun</option>
                                    {optionsAssignation(reviseurs, dossier.reviseur).map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label>Formaliste</Label>
                                <select
                                    value={form.formaliste_id}
                                    onChange={f("formaliste_id")}
                                    className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-seal"
                                >
                                    <option value="">Aucun</option>
                                    {optionsAssignation(formalistes, dossier.formaliste).map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </>
                    )}
                    <div className="space-y-1.5">
                        <Label>Notes</Label>
                        <textarea
                            value={form.notes}
                            onChange={f("notes")}
                            rows={3}
                            placeholder="Contexte, remarques ou instructions particulières…"
                            className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-seal resize-none"
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Annuler
                        </Button>
                        <Button type="submit">Enregistrer</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        {/* La fiche est une référence vivante : la corriger ici vaut pour tous les dossiers
            qui la citent (ClientProjectionService reprojette côté serveur). Le dossier, lui,
            ne change que si l'on enregistre — la fiche corrigée reste donc désignée. */}
        <ModalNouveauClient
            open={editionFiche}
            client={clientPrincipal}
            contexte="Client du dossier"
            onClose={() => setEditionFiche(false)}
            onCreated={(client) => {
                setClientPrincipal(client);
                setEditionFiche(false);
            }}
        />
        </>
    );
}

// ── Modal : modifier le questionnaire ───────────────────────────────────────

// `societe` est passee en prop et non lue depuis usePage() : ce composant recoit deja son
// dossier ainsi, et un second canal de lecture pour la meme page rendrait les deux
// sources divergentes au premier rafraichissement partiel (`router.reload({ only })`).
function ModalEditQuestionnaire({ open, onClose, dossier, societe }) {
    const questKey = TYPE_ACTE_CODE_MAP[dossier.typeActe?.code];
    const fields = QUESTIONNAIRES[questKey] ?? [];
    const [formValues, setFormValues] = useState(dossier.questionnaire ?? {});
    const [stagedPieces, setStagedPieces] = useState({});

    // Brouillon local de la correction en cours : fermer le modal par megarde, ou perdre
    // l'onglet, ne doit pas coûter la saisie. Local et non serveur : le questionnaire en base
    // est l'instantané qui alimente les actes — on n'y écrit qu'à l'enregistrement explicite.
    // Les pièces en attente (`stagedPieces`) n'en font pas partie : ce sont des `File`, qui ne
    // se sérialisent pas. Voir `lib/enregistrementAutomatique.js`.
    const {
        brouillon: brouillonQuestionnaire,
        reprendre: reprendreBrouillon,
        oublier: oublierBrouillon,
        enregistreA: brouillonEnregistreA,
    } = useBrouillonLocal({
        cle: `questionnaire.${dossier.id}`,
        valeur: formValues,
        actif: open,
    });
    // Proposé seulement s'il **diffère** de ce que le serveur sert : un brouillon identique au
    // questionnaire enregistré n'a rien à reprendre, et le bandeau ne ferait qu'inquiéter.
    const brouillonAProposer =
        open &&
        brouillonQuestionnaire &&
        JSON.stringify(brouillonQuestionnaire.valeur ?? {}) !==
            JSON.stringify(dossier.questionnaire ?? {});
    const [previewKey, setPreviewKey] = useState(null);
    const [clientLinks, setClientLinks] = useState(() =>
        initialClientLinks(fields, dossier.parties),
    );
    const [creatingClientForGroup, setCreatingClientForGroup] = useState(null);
    const [editingClient, setEditingClient] = useState(null);
    const [saisieLibreRoles, setSaisieLibreRoles] = useState({});
    const partiesById = useMemo(
        () => Object.fromEntries((dossier.parties ?? []).map((p) => [p.id, p])),
        [dossier.parties],
    );
    // Modifications statutaires mutuellement exclusives — mêmes exclusions qu'à la création : un
    // garde-fou posé d'un seul côté laisserait la combinaison interdite ressaisissable ici.
    const typesModification = usePage().props.typesModification;
    const exclusionsModification =
        tableExclusionsModification(typesModification);
    // Lu ici, une fois : il était lu par `usePage()` **dans le JSX** du rendu des sections, donc
    // un hook appelé seulement quand une section de rôle se rend — même défaut que celui corrigé
    // dans Create.jsx le 2026-11-16 (ordre des hooks variable d'un rendu à l'autre).
    const piecesRequises = usePage().props.piecesRequises;

    // Tenue des pièces en attente quand une ligne de bloc disparaît ou change de personne —
    // mêmes règles qu'à la création (lib/piecesStagees.js, retour R06).
    const ligneRetiree = (blocId, idx) =>
        setStagedPieces((prev) =>
            transformerGroupes(prev, [blocId, groupeRepresentant(blocId)], (g) =>
                apresRetraitLigne(g, idx),
            ),
        );
    const personneDeLigneChangee = (blocId, idx, cible) =>
        setStagedPieces((prev) =>
            transformerGroupes(
                prev,
                [cible === "representant" ? groupeRepresentant(blocId) : blocId],
                (g) => sansLigne(g, idx),
            ),
        );

    const handleStagedPieceChange = (groupName, key, file) => {
        setStagedPieces((prev) => ({
            ...prev,
            [groupName]: {
                ...(prev[groupName] || {}),
                [key]: file,
            },
        }));
    };

    useEffect(() => {
        if (open) {
            setFormValues(
                attachPartieIds(
                    fields,
                    dossier.questionnaire ?? {},
                    dossier.parties,
                ),
            );
            setClientLinks(initialClientLinks(fields, dossier.parties));
            setSaisieLibreRoles(
                saisieLibreInitiale(
                    fields,
                    dossier.questionnaire,
                    initialClientLinks(fields, dossier.parties),
                ),
            );
            setStagedPieces({});
            setPreviewKey(null);
        }
    }, [open]);

    // ── Capital après modification ───────────────────────────────────────────
    // ⚠️ **Ce calcul manquait ici.** Il n'existait qu'à la création : un dossier corrigé
    // depuis cette modale gardait son capital « après » périmé, et les statuts mis à jour, le
    // procès-verbal et la DNSV pouvaient dès lors porter trois chiffres différents. Même
    // module que `Dossiers/Create.jsx`, donc plus de divergence possible.
    useEffect(
        () => {
            setFormValues((prev) =>
                appliquerCalculs(prev, capitauxApresModification(prev)),
            );
        },
        CHAMPS_SOURCES_CAPITAL.map((cle) => formValues[cle]),
    );

    // ── Valeur nominale d'une part ───────────────────────────────────────────
    // ⚠️ **Ce calcul manquait ici aussi**, et pour la même raison : il vivait en dur dans
    // l'assistant de création. Le champ y est `readonly` dans les six questionnaires de
    // création, et restait saisissable dans celui de modification — même champ, même formule.
    useEffect(
        () => {
            setFormValues((prev) =>
                appliquerCalculs(prev, valeurNominaleCalculee(prev)),
            );
        },
        CHAMPS_SOURCES_VALEUR_NOMINALE.map((cle) => formValues[cle]),
    );

    // Les personnes que le dossier connaît. ⚠️ `societe` est une **prop** de cette modale, pas
    // un `usePage()` : la lire deux fois avait déjà causé une erreur de portée ici.
    const listesDynamiques = useMemo(
        () => optionsDynamiques({ etatSociete: societe?.etat, formValues }),
        [
            societe?.etat,
            formValues["modif.cessionnaires"],
            formValues["modif.souscripteurs"],
            formValues["modif.cedants"],
            formValues["gerant_entrant.prenom_nom"],
        ],
    );

    // Pourcentages de la répartition — même module, même garde anti-boucle qu'à la création.
    useEffect(() => {
        setFormValues((prev) => {
            const lignes = prev["modif.repartition_apres"];
            const calcule = pourcentagesRepartition(
                lignes,
                partsProjetees(prev),
            );

            return calcule === lignes
                ? prev
                : { ...prev, "modif.repartition_apres": calcule };
        });
    }, [
        formValues["modif.repartition_apres"],
        formValues["soc.nombre_parts"],
        formValues["modif.augmentation_parts_nouvelles"],
        formValues["modif.diminution_parts_annulees"],
    ]);

    /**
     * Ce rôle était-il déjà tenu par **quelqu'un d'autre** ?
     *
     * Le premier rattachement complète une identité ; un changement de titulaire la remplace.
     * Seul le second doit effacer ce que la nouvelle fiche ne porte pas.
     */
    /**
     * Ce que le registre sait déjà de la personne qu'on rattache à une ligne — ses parts.
     *
     * Miroir de `Dossiers/Create` : le bloc répétable ne connaît ni la société du dossier ni le
     * sens de ses champs. ⚠️ `societe` est une **prop** de cette modale, pas un `usePage()`.
     */
    const valeursRegistre = (client) => valeursDuRegistrePour(societe?.etat, client);

    const estUnAutreTitulaire = (role, client) => {
        const ancien = clientLinks[role];
        return !!ancien?.id && ancien.id !== client?.id;
    };

    const applyClientToSection = (group, client) => {
        const prefix = group.fields[0].id.split(".")[0];
        // Le schéma **complet** du rôle, pas le groupe rendu : voir champsDuRole().
        const fieldIds = champsDuRole(allFields, group.clientRole);
        const mapped = mapClientToPrefixedFields(client, prefix, fieldIds, "", {
            // Changer de titulaire, c'est effacer ce que la nouvelle fiche ne porte pas :
            // sinon le lieu de naissance et le numéro de pièce du précédent restent, masqués
            // par la fiche donc invisibles (voir mapClientToPrefixedFields).
            remplacement: estUnAutreTitulaire(group.clientRole, client),
        });
        setFormValues((prev) => ({ ...prev, ...mapped }));
        setClientLinks((prev) => ({ ...prev, [group.clientRole]: client }));
    };

    /** Même projection, au sous-préfixe près — miroir de Create.jsx. */
    const applyClientToRepresentant = (group, client) => {
        const prefix = group.fields[0].id.split(".")[0];
        const fieldIds = champsDuRole(allFields, group.clientRole);
        const mapped = mapClientToPrefixedFields(
            client,
            prefix,
            fieldIds,
            "repr_",
            {
                remplacement: estUnAutreTitulaire(
                    roleRepresentant(group.clientRole),
                    client,
                ),
            },
        );
        setFormValues((prev) => ({ ...prev, ...mapped }));
        setClientLinks((prev) => ({
            ...prev,
            [roleRepresentant(group.clientRole)]: client,
        }));
    };

    /*
     * ⚠️ **Détacher une fiche, c'est aussi rendre ses pièces** — corrigé le 2026-12-10.
     *
     * Rattacher une fiche reprend d'office les pièces déjà fournies par cette personne. La
     * remplacer les purgeait ; la détacher ne purgeait rien, et les pièces du précédent
     * restaient listées, cochées, rattachées à personne. Même geste qu'à la création.
     */
    const unlinkClientFromSection = (role) => {
        setStagedPieces((prev) => sansGroupe(prev, role));
        setClientLinks((prev) => {
            const next = { ...prev };
            delete next[role];
            return next;
        });
    };

    /** Reprendre un brouillon, sans refermer la saisie d'un représentant qu'il portait. */
    const reprendreSaisie = (valeurs) => {
        setFormValues(valeurs);
        setSaisieLibreRoles((prev) => ({
            ...prev,
            ...saisieLibreInitiale(fields, valeurs, clientLinks),
        }));
    };

    const toggleSaisieLibre = (role, actif) => {
        setSaisieLibreRoles((prev) => ({ ...prev, [role]: actif }));
        if (actif) unlinkClientFromSection(role);
    };

    // Dès qu'une fiche est rattachée, ses champs d'identité sortent du formulaire :
    // même règle que dans l'assistant de création (voir Create.jsx).
    const champsAffichables = (group) => {
        if (!group.clientRole) return group.fields;

        // Décidé **par personne** : une section peut en porter deux, la partie et son
        // représentant, chacune avec ou sans sa propre fiche. Rattacher celle du représenté ne
        // doit pas faire disparaître les champs du mandataire, qui n'en a pas.
        const fichesLiees = {
            partie: clientLinks[group.clientRole] ?? null,
            representant:
                clientLinks[roleRepresentant(group.clientRole)] ?? null,
            representantLibre:
                !!saisieLibreRoles[roleRepresentant(group.clientRole)],
        };

        return group.fields.filter(
            (f) =>
                f.type === "repeatable" ||
                f.type === "checkbox" ||
                f.type === "checkbox_required" ||
                f.type === "checkbox_group" ||
                !identiteMasquee(f.id, fichesLiees),
        );
    };

    const champsIdentiteManquants = (group, personne = "partie") => {
        const role =
            personne === "representant"
                ? roleRepresentant(group.clientRole)
                : group.clientRole;
        if (!group.clientRole || !clientLinks[role]) return [];

        return group.fields
            .filter(
                (f) =>
                    f.required &&
                    estChampIdentite(f.id) &&
                    personneDuChamp(f.id) === personne &&
                    !formValues[f.id],
            )
            .map((f) => f.label);
    };

    const submit = (e) => {
        e.preventDefault();

        // Purgé des champs des blocs décochés, exactement comme à la création : décocher une
        // modification sans effacer ses valeurs les laisserait projetées dans les actes régénérés
        // par cette action (voir purgerChampsInvisibles). Sert aussi aux `parties`, pour qu'une
        // cession retirée ne conserve pas ses cédants.
        const donneesSoumises = purgerChampsInvisibles(fields, formValues);

        router.patch(
            `/dossiers/${dossier.reference}/questionnaire`,
            {
                donnees: donneesSoumises,
                parties: buildPartiesPayload(
                    fields,
                    donneesSoumises,
                    clientLinks,
                    stagedPieces,
                    {},
                    // Les Partie déjà enregistrées : sans elles, les sections scalaires
                    // repartaient sans `partie_id` et le serveur les détruisait puis les
                    // recréait à chaque enregistrement, pièces comprises.
                    dossier.parties ?? [],
                ),
                managedRoles: getManagedClientRoles(fields),
            },
            {
                forceFormData: true,
                // Enregistré : le brouillon local n'a plus lieu d'être, et le garder ferait
                // reproposer à la prochaine ouverture une saisie déjà en base.
                onSuccess: () => {
                    oublierBrouillon();
                    onClose();
                },
                onError: notifyValidationError,
            },
        );
    };

    // Si aucun schéma connu, afficher les champs existants en mode générique
    const genericFields =
        fields.length === 0
            ? Object.keys(dossier.questionnaire ?? {}).map((k) => ({
                  id: k,
                  label: k,
                  type: "text",
              }))
            : [];

    const allFields = fields.length > 0 ? fields : genericFields;
    const visibleFields = getVisibleFields(allFields, formValues);

    // Personnes déjà désignées dans ce dossier, proposées dans chaque section — même source que
    // l'assistant de création (personnesDesignees), qui l'a introduite le 2026-11-26. Ce modal
    // n'en proposait aucune : il fallait rechercher dans le répertoire la personne que l'on
    // venait de désigner deux cartes plus haut.
    const personnesDuDossier = personnesDesignees(allFields, formValues, clientLinks);

    /** Ce que la section reprendra encore de la fiche ouverte — même calcul que l'assistant. */
    const attendusPour = (group) => {
        const complet = group?.clientRole
            ? groupFieldsBySection(allFields).find((g) => g.clientRole === group.clientRole)
            : null;
        if (!complet) return null;
        const prefixe = complet.fields[0].id.split(".")[0];

        return (fiche) =>
            manquantsPourFiche({
                champs: complet.fields,
                client: fiche,
                valeurs: formValues,
                prefixe,
                personne: group.cible === "representant" ? "representant" : "partie",
            });
    };

    /** Nature et valeurs de départ du modal de fiche — miroir de Create.jsx. */
    const cadreDeFiche = (group) => {
        if (!group?.clientRole || group.cible === "representant") return {};
        const complet = groupFieldsBySection(allFields).find((g) => g.clientRole === group.clientRole);
        if (!complet) return {};

        return {
            nature: natureDuRole(allFields, group.clientRole),
            initialValues: amorceDeFiche(complet.fields, formValues, complet.fields[0].id.split(".")[0]),
        };
    };

    /** Fiche créée ou corrigée : la reprojeter partout où ce formulaire la cite — voir reappliquerFiche(). */
    const ficheCorrigee = (client) => {
        setClientLinks((prev) => remplacerFicheDansLiens(prev, client));
        setFormValues((prev) => reappliquerFiche(allFields, prev, clientLinks, client));
    };

    /**
     * Nombre d'options chargées par champ géo, remonté par `LieuSelect`.
     *
     * Sert au blocant : sans cela il répondait « Choisissez une valeur » devant une liste vide —
     * or 33 des 39 communes n'ont aucun quartier au référentiel.
     */
    const [optionsGeo, setOptionsGeo] = useState({});
    const noterOptionsGeo = (id, nb) =>
        setOptionsGeo((p) => (p[id] === nb ? p : { ...p, [id]: nb }));

    /**
     * **Les mêmes règles que l'assistant de création**, par le même module.
     *
     * Le modal n'en avait aucune : les champs requis et la cohérence des dates n'étaient contrôlés
     * qu'à la création, et une correction ultérieure pouvait réintroduire une pièce expirant avant
     * sa délivrance. `step: 1` place l'appel sur l'étape « détails », la seule qui concerne le
     * questionnaire ; `objet`, `notaireId` et `reviseurId` sont neutralisés — ils appartiennent à la fiche, pas
     * au questionnaire, et sont déjà renseignés à ce stade.
     */
    const blocants = blocantsEtape({
        step: 1,
        // Sentinelle : `blocantsEtape` refuse d'évaluer sans type d'acte, mais le modal ne
        // s'ouvre que sur un dossier qui en a déjà un — il n'y a rien à choisir ici.
        typeActe: { id: "questionnaire-existant" },
        visibleFields,
        formValues,
        objet: "renseigné sur la fiche",
        notaireId: "renseigné sur la fiche",
        // Un dossier ancien peut n'avoir pas de certificateur : corriger son questionnaire ne doit
        // pas l'exiger. Sortir de l'Initialisation, si (DossierStepService).
        reviseurId: "renseigné sur la fiche",
        optionsGeo,
        estMasque: (field, groupe) =>
            !champsAffichables(groupe).some((f) => f.id === field.id),
    });

    const blocantsParChamp = motifsParChamp(blocants);

    return (
        <>
            <Dialog open={open} onOpenChange={onClose}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Modifier le questionnaire</DialogTitle>
                    </DialogHeader>
                    {/* Reprise d'une saisie interrompue. **Proposée, jamais appliquée d'office** :
                        le questionnaire en base alimente des actes déjà produits, et réappliquer
                        en silence une saisie plus ancienne y écraserait des corrections. */}
                    {brouillonAProposer && (
                        <div className="flex flex-col gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 sm:flex-row sm:items-center sm:justify-between">
                            <p className="text-sm text-amber-900">
                                Une saisie non enregistrée existe
                                {brouillonQuestionnaire.a
                                    ? ` (${dateEtHeure(brouillonQuestionnaire.a)})`
                                    : ""}
                                .
                            </p>
                            <div className="flex shrink-0 items-center gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        reprendreSaisie(reprendreBrouillon() ?? {})
                                    }
                                >
                                    Reprendre
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="text-amber-900"
                                    onClick={oublierBrouillon}
                                >
                                    Ignorer
                                </Button>
                            </div>
                        </div>
                    )}
                    <form onSubmit={submit}>
                        <div className="max-h-[62vh] overflow-y-auto space-y-4 py-2 pr-1">
                            {groupFieldsBySection(visibleFields).map(
                                (group, gi) => (
                                    <React.Fragment key={gi}>
                                        {group.name && (
                                            <div
                                                /* Ancre de la carte, préfixée comme les champs.
                                                   Un champ masqué par une fiche liée ne peut pas
                                                   être visé lui-même : son blocant renvoie ici
                                                   (voir ancreSection). L'assistant de création
                                                   posait cet identifiant, pas la modale — chaque
                                                   ligne de la liste y visait donc un élément
                                                   inexistant, et le clic ne faisait rien. */
                                                id={`qedit-${ancreSection(group.name)}`}
                                                className={cn(
                                                    "pb-1",
                                                    gi > 0 &&
                                                        "pt-4 border-t border-slate-100",
                                                )}
                                            >
                                                <h4 className="text-xs font-semibold text-slate-500 uppercase tracking-wider">
                                                    {group.name}
                                                </h4>
                                            </div>
                                        )}
                                        {/* `group.fields.length > 1` : même condition que l'assistant
                                            (`estSectionClient`). Une section encore repliée à sa seule case
                                            « le gérant est une personne différente… » ne produit aucune partie
                                            (`buildPartiesPayload` saute un groupe sans nom) : y proposer une
                                            fiche à rattacher faisait désigner quelqu'un pour rien. La case,
                                            elle, est rendue dans la liste à plat ci-dessous — donc toujours
                                            décochable. */}
                                        {group.clientRole && group.fields.length > 1 && (
                                            <div className="mb-1">
                                                {/* Même composant que l'assistant de création : la section
                                            désigne une fiche client au lieu de resaisir son identité,
                                            pour que création et édition ne divergent pas. */}
                                                <ClientRoleSection
                                                    roleLabel={group.name}
                                                    nature={natureDuRole(allFields, group.clientRole)}
                                                    linked={
                                                        clientLinks[
                                                            group.clientRole
                                                        ] ?? null
                                                    }
                                                    onSelect={(client) =>
                                                        applyClientToSection(
                                                            group,
                                                            client,
                                                        )
                                                    }
                                                    onUnlink={() =>
                                                        unlinkClientFromSection(
                                                            group.clientRole,
                                                        )
                                                    }
                                                    onCreateNew={() =>
                                                        setCreatingClientForGroup(
                                                            group,
                                                        )
                                                    }
                                                    onEditClient={(client) =>
                                                        setEditingClient(client)
                                                    }
                                                    personnesDuDossier={personnesDuDossier}
                                                    champsManquants={champsIdentiteManquants(
                                                        group,
                                                    )}
                                                    saisieLibre={
                                                        !!saisieLibreRoles[
                                                            group.clientRole
                                                        ]
                                                    }
                                                    onToggleSaisieLibre={(v) =>
                                                        toggleSaisieLibre(
                                                            group.clientRole,
                                                            v,
                                                        )
                                                    }
                                                    suggestionsRegistre={candidatsDuRegistre(
                                                        societe?.personnesConnues,
                                                        group.clientRole,
                                                    )}
                                                />

                                                {/* Le représentant, quand la personne se fait représenter.
                                            Même composant, même échappatoire « saisie libre » — il
                                            est une personne comme une autre. Les champs `repr_*`
                                            s'affichent dans la liste ci-dessous, comme ceux de la
                                            partie : cette modale est une liste à plat, pas la carte
                                            de l'assistant. */}
                                                {formValues[
                                                    `${group.fields[0].id.split(".")[0]}.est_represente`
                                                ] && (
                                                    <div className="mt-2 border-l-2 border-seal/25 pl-3">
                                                        <ClientRoleSection
                                                            roleLabel={libelleRepresentant(
                                                                formValues[
                                                                    `${group.fields[0].id.split(".")[0]}.representation_motif`
                                                                ],
                                                            )}
                                                            linked={
                                                                clientLinks[
                                                                    roleRepresentant(
                                                                        group.clientRole,
                                                                    )
                                                                ] ?? null
                                                            }
                                                            onSelect={(
                                                                client,
                                                            ) =>
                                                                applyClientToRepresentant(
                                                                    group,
                                                                    client,
                                                                )
                                                            }
                                                            onUnlink={() =>
                                                                unlinkClientFromSection(
                                                                    roleRepresentant(
                                                                        group.clientRole,
                                                                    ),
                                                                )
                                                            }
                                                            onCreateNew={() =>
                                                                setCreatingClientForGroup(
                                                                    {
                                                                        ...group,
                                                                        cible: "representant",
                                                                    },
                                                                )
                                                            }
                                                            onEditClient={(
                                                                client,
                                                            ) =>
                                                                setEditingClient(
                                                                    client,
                                                                )
                                                            }
                                                            personnesDuDossier={personnesDuDossier}
                                                            // Pas la personne représentée, répertoire
                                                            // compris : voir ClientPicker.
                                                            interdits={interditsPourRepresentant(
                                                                clientLinks[group.clientRole],
                                                            )}
                                                            champsManquants={champsIdentiteManquants(
                                                                group,
                                                                "representant",
                                                            )}
                                                            saisieLibre={
                                                                !!saisieLibreRoles[
                                                                    roleRepresentant(
                                                                        group.clientRole,
                                                                    )
                                                                ]
                                                            }
                                                            onToggleSaisieLibre={(
                                                                v,
                                                            ) =>
                                                                toggleSaisieLibre(
                                                                    roleRepresentant(
                                                                        group.clientRole,
                                                                    ),
                                                                    v,
                                                                )
                                                            }
                                                        />
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                        {champsAffichables(group).map(
                                            (field) => (
                                                <div
                                                    key={field.id}
                                                    data-champ={`qedit-${field.id}`}
                                                    className={classesChamp({
                                                        field,
                                                        enDefaut:
                                                            blocantsParChamp.has(
                                                                field.id,
                                                            ),
                                                    })}
                                                >
                                                    {/* Même moteur que l'assistant de création et que le
                                            formulaire public : un type ou un contrôle géré d'un seul
                                            côté rendait la valeur non modifiable après la création
                                            du dossier — c'est arrivé quatre fois. */}
                                                    <ChampQuestionnaire
                                                        field={field}
                                                        valeurs={formValues}
                                                        onPatch={(patch) =>
                                                            setFormValues(
                                                                (p) => ({
                                                                    ...p,
                                                                    ...patch,
                                                                }),
                                                            )
                                                        }
                                                        motif={blocantsParChamp.get(
                                                            field.id,
                                                        )}
                                                        idPrefix="qedit-"
                                                        peutAjouter
                                                        onNombreOptions={(nb) =>
                                                            noterOptionsGeo(
                                                                field.id,
                                                                nb,
                                                            )
                                                        }
                                                        rendreChoixMultiple={(
                                                            f,
                                                        ) => (
                                                            <ChoixMultiple
                                                                field={f}
                                                                valeurs={
                                                                    formValues[
                                                                        f.id
                                                                    ] ?? []
                                                                }
                                                                onChange={(
                                                                    val,
                                                                ) =>
                                                                    setFormValues(
                                                                        (
                                                                            p,
                                                                        ) => ({
                                                                            ...p,
                                                                            [f.id]: val,
                                                                        }),
                                                                    )
                                                                }
                                                                idPrefix="qedit-"
                                                                exclusions={
                                                                    exclusionsModification
                                                                }
                                                                masquees={
                                                                    f.id === "modif.types"
                                                                        ? optionsMasquees(
                                                                              typesModification,
                                                                              formValues["soc.forme"],
                                                                              formValues[f.id],
                                                                          )
                                                                        : []
                                                                }
                                                                libelle={(o) =>
                                                                    selonForme(
                                                                        o,
                                                                        formValues["soc.forme"],
                                                                        [],
                                                                    )
                                                                }
                                                            />
                                                        )}
                                                        optionsDynamiques={
                                                            listesDynamiques
                                                        }
                                                        rendreRepeatable={(
                                                            f,
                                                        ) => (
                                                            <RepeatableGroup
                                                                fieldDef={f}
                                                                typeActe={dossier.typeActe?.code}
                                                                donnees={formValues}
                                                                motifs={blocantsParChamp}
                                                                value={
                                                                    formValues[
                                                                        f.id
                                                                    ] ?? []
                                                                }
                                                                onChange={(
                                                                    val,
                                                                ) =>
                                                                    setFormValues(
                                                                        (
                                                                            p,
                                                                        ) => ({
                                                                            ...p,
                                                                            [f.id]: val,
                                                                        }),
                                                                    )
                                                                }
                                                                partiesById={
                                                                    partiesById
                                                                }
                                                                personnesDuDossier={personnesDuDossier}
                                                                onClientCreated={ficheCorrigee}
                                                                piecesRequises={piecesRequises}
                                                                stagedPieces={
                                                                    stagedPieces[
                                                                        f.id
                                                                    ] || {}
                                                                }
                                                                onStagedPieceChange={(
                                                                    key,
                                                                    file,
                                                                ) =>
                                                                    handleStagedPieceChange(
                                                                        f.id,
                                                                        key,
                                                                        file,
                                                                    )
                                                                }
                                                                onLigneRetiree={(
                                                                    idx,
                                                                ) =>
                                                                    ligneRetiree(
                                                                        f.id,
                                                                        idx,
                                                                    )
                                                                }
                                                                onPersonneChangee={(
                                                                    idx,
                                                                    cible,
                                                                ) =>
                                                                    personneDeLigneChangee(
                                                                        f.id,
                                                                        idx,
                                                                        cible,
                                                                    )
                                                                }
                                                                optionsDynamiques={
                                                                    listesDynamiques
                                                                }
                                                                valeursRegistre={
                                                                    valeursRegistre
                                                                }
                                                            />
                                                        )}
                                                    />
                                                </div>
                                            ),
                                        )}
                                        {/* Pièces justificatives pour les rôles simples (non-répétables) */}
                                        {(() => {
                                            if (!group.clientRole) return null;
                                            if (
                                                group.fields.some(
                                                    (f) =>
                                                        f.type === "repeatable",
                                                )
                                            )
                                                return null;
                                            // Section repliée (gérant = associé unique) : aucune partie n'en
                                            // naît, une pièce déposée ici serait jetée — miroir de Create.jsx.
                                            if (group.fields.length <= 1) return null;

                                            // Une Partie déjà enregistrée a sa vraie checklist sur l'onglet
                                            // Informations, alimentée par `piecesChecklist()` : la proposer ici
                                            // en second exemplaire ferait deux endroits pour déposer la même
                                            // pièce. Ce dépôt-ci ne sert donc qu'aux personnes pas encore créées.
                                            //
                                            // Le test portait sur `clientLinks`, c'est-à-dire sur la présence
                                            // d'une **fiche client** — pas d'une Partie. Rattacher une fiche à une
                                            // personne que le dossier ne porte pas encore suffisait donc à faire
                                            // disparaître le dépôt, sans qu'aucune checklist ne prenne le relais.
                                            const partieExistante = (
                                                dossier.parties ?? []
                                            ).some(
                                                (p) =>
                                                    p.role === group.clientRole,
                                            );
                                            if (partieExistante) return null;

                                            // Règle servie par le serveur — voir lib/piecesRequises.js. La copie
                                            // qui vivait ici nommait sept rôles sans jeu déclaré côté PHP, et la
                                            // prop n'était même pas passée par `show()` : cette section était donc
                                            // toujours vide.
                                            const piecesRequisesSection =
                                                piecesRequisesPour(
                                                    piecesRequises,
                                                    {
                                                        role: group.clientRole,
                                                        typeActe: dossier.typeActe?.code,
                                                        donnees: formValues,
                                                        typePersonne:
                                                            formValues[
                                                                `${group.fields[0].id.split(".")[0]}.type_personne`
                                                            ],
                                                        // Le titre du représentant (procuration…) —
                                                        // retour R06, 2026-11-16.
                                                        motif: formValues[
                                                            `${group.fields[0].id.split(".")[0]}.est_represente`
                                                        ]
                                                            ? MOTIF_REPRESENTATION_PAR_LIBELLE[
                                                                  formValues[
                                                                      `${group.fields[0].id.split(".")[0]}.representation_motif`
                                                                  ]
                                                              ]
                                                            : undefined,
                                                    },
                                                );
                                            const piecesKeys = Object.keys(
                                                piecesRequisesSection,
                                            );

                                            if (piecesKeys.length === 0)
                                                return null;

                                            return (
                                                <div className="mt-4 pt-4 border-t border-slate-100 divide-y divide-slate-50/80">
                                                    <p className="text-xs font-semibold uppercase tracking-wide text-slate-500 mb-2 px-1">
                                                        Pièces justificatives
                                                        requises (création)
                                                    </p>
                                                    {piecesKeys.map((cat) => {
                                                        const key = cat;
                                                        const previewId = `${group.clientRole}:${key}`;
                                                        return (
                                                            <PieceStagedRow
                                                                key={key}
                                                                piece={{
                                                                    label: piecesRequisesSection[
                                                                        key
                                                                    ],
                                                                }}
                                                                file={
                                                                    stagedPieces[
                                                                        group
                                                                            .clientRole
                                                                    ]?.[key]
                                                                }
                                                                onFileSelected={(
                                                                    f,
                                                                ) =>
                                                                    handleStagedPieceChange(
                                                                        group.clientRole,
                                                                        key,
                                                                        f,
                                                                    )
                                                                }
                                                                isPreviewOpen={
                                                                    previewKey ===
                                                                    previewId
                                                                }
                                                                onTogglePreview={() =>
                                                                    setPreviewKey(
                                                                        (k) =>
                                                                            k ===
                                                                            previewId
                                                                                ? null
                                                                                : previewId,
                                                                    )
                                                                }
                                                            />
                                                        );
                                                    })}
                                                </div>
                                            );
                                        })()}
                                    </React.Fragment>
                                ),
                            )}
                            {allFields.length === 0 && (
                                <p className="text-sm text-slate-400 italic py-4 text-center">
                                    Aucun champ de questionnaire trouvé.
                                </p>
                            )}
                        </div>
                        {/* Ce qui manque, **énuméré** — comme dans l'assistant de création. Le modal
                        n'affichait rien : on enregistrait un questionnaire incohérent sans le
                        savoir, et le serveur ne validait pas davantage. */}
                        {/* Le **même** panneau que l'assistant de création, et non une liste
                            recopiée : celle d'ici ne savait que défiler, alors qu'un champ porté
                            par une fiche liée se remplit dans la modale de la fiche. Les deux
                            écrans divergeaient donc sur le seul cas où le geste comptait. */}
                        <div className="mt-3">
                            <BlocantsPanel
                                blocants={blocants}
                                repliable={false}
                                idPrefix="qedit-"
                                libelleFin="avant enregistrement"
                                onOuvrirFiche={(role) => {
                                    const client = clientLinks[role];
                                    if (client) setEditingClient(client);
                                }}
                            />
                        </div>

                        <DialogFooter className="pt-4 mt-2 border-t border-slate-100 sm:justify-between">
                            {/* Dire que c'est conservé : sans cela, « Annuler » a l'air de tout
                                perdre, et l'on hésite à fermer. */}
                            <span className="text-xs text-slate-400 sm:self-center">
                                {brouillonEnregistreA
                                    ? `Saisie conservée (${heureCourte(brouillonEnregistreA)})`
                                    : ""}
                            </span>
                            <div className="flex items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={onClose}
                            >
                                Annuler
                            </Button>
                            <Button
                                type="submit"
                                disabled={blocants.length > 0}
                            >
                                Enregistrer le questionnaire
                            </Button>
                            </div>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
            <ModalNouveauClient
                {...cadreDeFiche(creatingClientForGroup)}
                open={creatingClientForGroup !== null}
                onClose={() => setCreatingClientForGroup(null)}
                champsAttendus={attendusPour(creatingClientForGroup)}
                contexte={creatingClientForGroup?.name}
                onCreated={(client) => {
                    // Une seule modale pour les deux personnes d'une section — le groupe porte
                    // `cible` quand la création vient de la carte du représentant. Miroir de
                    // Create.jsx : les deux écrans doivent se comporter pareil.
                    if (creatingClientForGroup.cible === "representant") {
                        applyClientToRepresentant(
                            creatingClientForGroup,
                            client,
                        );
                    } else {
                        applyClientToSection(creatingClientForGroup, client);
                    }
                    setCreatingClientForGroup(null);
                }}
            />
            {/* Correction en place de la fiche rattachée — la nouvelle valeur se propage
            à tous les rôles qui la désignent, ici et dans les autres dossiers
            (voir ClientProjectionService côté serveur). */}
            <ModalNouveauClient
                open={editingClient !== null}
                client={editingClient}
                onClose={() => setEditingClient(null)}
                onCreated={(client) => {
                    ficheCorrigee(client);
                    setEditingClient(null);
                }}
            />
        </>
    );
}

// ── Composant : onglet Informations ─────────────────────────────────────────

function PartiePhotoAvatar({ partie, canEdit }) {
    const inputRef = useRef(null);
    const [uploading, setUploading] = useState(false);

    const handleFile = (file) => {
        if (!file) return;
        setUploading(true);
        router.post(
            `/parties/${partie.id}/photo`,
            { fichier: file },
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onError: notifyValidationError,
                onFinish: () => setUploading(false),
            },
        );
    };

    return (
        <div className="relative shrink-0">
            <Avatar className="h-10 w-10">
                {partie.photo?.has_file ? (
                    <img
                        src={partie.photo.url_preview}
                        alt={partie.nom}
                        className="h-full w-full object-cover rounded-full"
                    />
                ) : (
                    <AvatarFallback className="bg-ink text-white text-sm">
                        {partie.initiales ??
                            partie.nom
                                ?.split(" ")
                                .map((n) => n[0])
                                .join("")
                                .slice(0, 2)}
                    </AvatarFallback>
                )}
            </Avatar>
            {canEdit && (
                <>
                    <input
                        ref={inputRef}
                        type="file"
                        accept="image/*"
                        className="hidden"
                        onChange={(e) => handleFile(e.target.files?.[0])}
                    />
                    <button
                        type="button"
                        onClick={() => inputRef.current?.click()}
                        disabled={uploading}
                        title="Changer la photo"
                        className="absolute -bottom-1 -right-1 h-4.5 w-4.5 rounded-full bg-seal text-white flex items-center justify-center border border-white"
                    >
                        <Upload className="h-2.5 w-2.5" />
                    </button>
                </>
            )}
        </div>
    );
}

function PartiePiecesList({ partie, canEdit, onAjouter }) {
    if (!partie.pieces?.length && !canEdit) return null;

    return (
        <div className="mt-3 pt-3 border-t border-slate-100 flex flex-wrap items-center gap-1.5">
            {partie.pieces?.map((piece) => (
                <span
                    key={piece.id}
                    className="inline-flex items-center gap-1.5 text-[11px] pl-2 pr-1 py-1 rounded-full border border-slate-200 bg-slate-50 text-slate-600"
                >
                    <FileText className="h-3 w-3 shrink-0" />
                    {piece.nom}
                    {piece.has_file && (
                        <a
                            href={piece.url_download}
                            download
                            className="text-seal hover:text-seal-hover"
                            title="Télécharger"
                        >
                            <Download className="h-3 w-3" />
                        </a>
                    )}
                    {/* `peut_supprimer` et non `canEdit` : le bouton s'affichait sous `gererPieces`
                        alors que le serveur exigeait `genererDocuments` — 403 à l'Initialisation
                        (retour R07, 2026-11-16). Le droit vient de DocumentFichierPolicy. */}
                    {piece.peut_supprimer && (
                        <button
                            type="button"
                            onClick={() =>
                                router.delete(`/documents/${piece.id}`, {
                                    preserveScroll: true,
                                })
                            }
                            className="text-slate-300 hover:text-danger"
                            title="Supprimer"
                        >
                            <X className="h-3 w-3" />
                        </button>
                    )}
                </span>
            ))}
            {canEdit && (
                <button
                    type="button"
                    onClick={onAjouter}
                    className="inline-flex items-center gap-1 text-[11px] px-2 py-1 rounded-full border border-dashed border-slate-300 text-slate-400 hover:text-seal hover:border-seal transition-colors"
                >
                    <Plus className="h-3 w-3" /> Pièce
                </button>
            )}
        </div>
    );
}

function ModalAjouterPiecePartie({ partie, onClose }) {
    const [nom, setNom] = useState("");
    const [fichier, setFichier] = useState(null);
    const [saving, setSaving] = useState(false);
    const [fichierErreur, setFichierErreur] = useState(null);

    const ALLOWED_EXTS = [".pdf", ".jpg", ".jpeg", ".png", ".doc", ".docx"];
    const MAX_SIZE_MB = 20;

    const handleFichierChange = (file) => {
        setFichierErreur(null);
        if (!file) {
            setFichier(null);
            return;
        }
        const ext = "." + file.name.split(".").pop().toLowerCase();
        if (!ALLOWED_EXTS.includes(ext)) {
            setFichierErreur(
                `Format non autorisé. Formats acceptés : PDF, JPG, PNG, DOC, DOCX.`,
            );
            setFichier(null);
            return;
        }
        if (file.size > MAX_SIZE_MB * 1024 * 1024) {
            setFichierErreur(
                `Fichier trop volumineux (${(file.size / (1024 * 1024)).toFixed(1)} Mo). Max : ${MAX_SIZE_MB} Mo.`,
            );
            setFichier(null);
            return;
        }
        setFichier(file);
    };

    useEffect(() => {
        if (partie) {
            setNom("");
            setFichier(null);
        }
    }, [partie?.id]);

    const submit = () => {
        if (!nom.trim() || !fichier) return;
        setSaving(true);
        router.post(
            `/parties/${partie.id}/pieces`,
            { nom: nom.trim(), fichier },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: onClose,
                onError: notifyValidationError,
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <Dialog open={!!partie} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        Ajouter une pièce{partie ? ` — ${partie.nom}` : ""}
                    </DialogTitle>
                </DialogHeader>
                <div className="space-y-3 py-2">
                    <div className="space-y-1.5">
                        <Label>Nom de la pièce</Label>
                        <Input
                            placeholder="ex : CNI, passeport…"
                            value={nom}
                            onChange={(e) => setNom(e.target.value)}
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label>Fichier</Label>
                        <Input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                            onChange={(e) =>
                                handleFichierChange(e.target.files?.[0] ?? null)
                            }
                        />
                        {fichierErreur && (
                            <p className="text-xs text-danger-text">
                                {fichierErreur}
                            </p>
                        )}
                    </div>
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Annuler
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={saving || !nom.trim() || !fichier}
                    >
                        {saving ? "Ajout…" : "Ajouter"}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Société du registre sur laquelle porte le dossier, et — pour une modification — ce que
 * celle-ci implique : impact statutaire, actes produits, formalités à venir.
 *
 * Ces informations étaient calculées côté serveur depuis le 2026-08-05
 * (`TypeModificationStatutaire`, `ReglesSocieteService::modificationStatutaire()`) sans être
 * affichées nulle part : en consultant un dossier, on ne pouvait pas savoir pourquoi tel acte
 * y figure et tel autre non, ni quelles démarches allaient suivre.
 */
function SocieteEtModificationCard({ societe, modificationStatutaire }) {
    if (!societe && !modificationStatutaire) return null;

    const montant = (v) =>
        v ? `${Math.round(Number(v)).toLocaleString("fr-FR")} GNF` : "—";

    return (
        <Card>
            <CardHeader className="pb-3">
                <CardTitle className="flex items-center gap-2">
                    <Building2 className="h-4 w-4 text-blue-600" />
                    {modificationStatutaire
                        ? "Société modifiée"
                        : "Société concernée"}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
                {societe && (
                    <dl className="grid grid-cols-1 gap-x-8 gap-y-3 sm:grid-cols-3">
                        <div className="space-y-0.5">
                            <dt className="text-xs font-semibold uppercase tracking-wider text-slate-400">
                                Dénomination
                            </dt>
                            <dd className="text-sm text-slate-800">
                                {societe.nom_complet || societe.denomination}
                            </dd>
                        </div>
                        <div className="space-y-0.5">
                            <dt className="text-xs font-semibold uppercase tracking-wider text-slate-400">
                                Forme
                            </dt>
                            <dd className="text-sm text-slate-800">
                                {societe.forme_label || societe.forme || "—"}
                            </dd>
                        </div>
                        <div className="space-y-0.5">
                            <dt className="text-xs font-semibold uppercase tracking-wider text-slate-400">
                                RCCM
                            </dt>
                            <dd className="font-ref text-sm text-slate-800">
                                {societe.rccm_numero || "—"}
                            </dd>
                        </div>
                        <div className="space-y-0.5">
                            <dt className="text-xs font-semibold uppercase tracking-wider text-slate-400">
                                Capital au registre
                            </dt>
                            <dd className="font-ref text-sm text-slate-800">
                                {montant(societe.capital_chiffres)}
                            </dd>
                        </div>
                        <div className="space-y-0.5 sm:col-span-2">
                            <dt className="text-xs font-semibold uppercase tracking-wider text-slate-400">
                                Siège au registre
                            </dt>
                            <dd className="text-sm text-slate-800">
                                {[
                                    societe.siege_quartier,
                                    societe.siege_commune,
                                    societe.siege_ville,
                                ]
                                    .filter(Boolean)
                                    .join(", ") || "—"}
                            </dd>
                        </div>
                    </dl>
                )}

                {societe && modificationStatutaire && (
                    <p className="rounded-md border border-slate-200 bg-slate-50/70 p-2.5 text-xs text-slate-500">
                        Ces valeurs sont celles du registre. Elles seront mises
                        à jour automatiquement quand la modification deviendra
                        effective, à l'entrée du dossier en Expédition —
                        c'est-à-dire une fois les formalités RCCM revenues.
                    </p>
                )}

                {modificationStatutaire && (
                    <div className="space-y-3 rounded-lg border border-seal/30 bg-seal-light/50 p-3">
                        <div>
                            <p className="text-[10px] font-semibold uppercase tracking-wider text-slate-500">
                                Modifications décidées
                            </p>
                            <div className="mt-1 flex flex-wrap gap-1.5">
                                {modificationStatutaire.types.map((t) => (
                                    <span
                                        key={t.valeur}
                                        className="rounded-full border border-seal/30 bg-white px-2.5 py-0.5 text-xs text-slate-700"
                                    >
                                        {t.label}
                                    </span>
                                ))}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <p className="text-[10px] font-semibold uppercase tracking-wider text-slate-500">
                                    Impact
                                </p>
                                <ul className="mt-0.5 space-y-0.5 text-xs text-slate-600">
                                    <li>
                                        {modificationStatutaire.impacteStatuts
                                            ? "Statuts à mettre à jour"
                                            : "Statuts inchangés"}
                                    </li>
                                    <li>
                                        {modificationStatutaire.impacteRccm
                                            ? "Enregistrement au RCCM requis"
                                            : "Pas de passage au RCCM"}
                                    </li>
                                    <li>
                                        {modificationStatutaire.exigeDnsv
                                            ? "DNSV à établir (capital augmenté)"
                                            : "Aucune DNSV"}
                                    </li>
                                </ul>
                            </div>
                            <div>
                                <p className="text-[10px] font-semibold uppercase tracking-wider text-slate-500">
                                    Actes attendus au dossier
                                </p>
                                {/* Chaque acte dit s'il est réellement produisible. Le panneau
                                    dérive de l'enum, la génération lit les modèles : annoncer
                                    « Déclaration de modification RCCM » quand aucun modèle actif ne
                                    peut la produire rendait l'onglet Actes vide et inexplicable. */}
                                <ul className="mt-0.5 space-y-0.5 text-xs text-slate-600">
                                    {(
                                        modificationStatutaire.documents ??
                                        Object.entries(
                                            modificationStatutaire.documentsRequis,
                                        ).map(([slug, label]) => ({
                                            slug,
                                            label,
                                            disponible: true,
                                        }))
                                    ).map((doc) => (
                                        <li
                                            key={doc.slug}
                                            className="flex items-start gap-1.5"
                                        >
                                            {doc.disponible ? (
                                                <CheckCircle2 className="mt-0.5 h-3 w-3 shrink-0 text-success" />
                                            ) : (
                                                <AlertCircle className="mt-0.5 h-3 w-3 shrink-0 text-warning-text" />
                                            )}
                                            <span
                                                className={
                                                    doc.disponible
                                                        ? ""
                                                        : "text-warning-text"
                                                }
                                            >
                                                {doc.label}
                                                {!doc.disponible && (
                                                    <>
                                                        {" — "}
                                                        <Link
                                                            href="/modeles"
                                                            className="underline hover:no-underline"
                                                        >
                                                            modèle manquant
                                                        </Link>
                                                    </>
                                                )}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

function InformationsTab({
    dossier,
    can,
    onEditQuest,
    managedRoles,
    onSupprimerPersonne,
    societe,
    modificationStatutaire,
}) {
    const [pieceModalPartie, setPieceModalPartie] = useState(null);
    const [previewPieceKey, setPreviewPieceKey] = useState(null);
    const togglePreviewPiece = (partieId, categorie) => {
        const key = `${partieId}:${categorie}`;
        setPreviewPieceKey((k) => (k === key ? null : key));
    };

    // Redirection depuis la création du dossier (?focus=pieces, voir DossierController::store()).
    //
    // ⚠️ **Le paramètre n'affiche plus qu'une bannière : il ne fait plus défiler.** Le défilement
    // automatique ouvrait la page sur son milieu, en sautant deux choses placées au-dessus : le
    // panneau « Conditions requises », qui énumère **tout** ce qui bloque — pièces comprises, avec
    // un bouton qui y mène — et la carte de l'accord client. Or le message de création dit
    // « déposez l'accord du client **et** complétez les pièces » : on atterrissait donc sur la
    // seconde moitié de la consigne sans avoir vu la première. Signalé en usage réel le
    // 2026-10-05 ; mesuré, 20 dossiers sur 27 déclenchaient ce saut.
    //
    // La bannière, elle, garde son intérêt : elle explique *pourquoi* la carte compte, à qui y
    // arrive. C'est l'invitation qui était utile, pas le déplacement forcé.
    const [showFocusPiecesBanner] = useState(
        () =>
            new URLSearchParams(window.location.search).get("focus") ===
            "pieces",
    );

    /**
     * Rôles réellement présents au dossier et porteurs de pièces — « associé/gérant » était écrit
     * pour une constitution et s'affichait tel quel sur une modification, dont les personnes sont
     * des cédants, cessionnaires, souscripteurs ou gérants entrants.
     */
    const rolesAvecPieces = [
        ...new Set(
            (dossier.parties ?? [])
                .filter((p) => p.piecesChecklist?.length > 0)
                .map((p) => String(p.role ?? "").replace(/_/g, " ")),
        ),
    ].join(", ");

    /** Pièces que cette personne a déjà fournies ailleurs et qui manquent ici. */
    const nbReprises = (partie) =>
        (partie.piecesChecklist ?? []).filter((i) => !i.aUnFichier && i.reprise)
            .length;

    /**
     * Les représentants sont rendus **à l'intérieur** de la carte de la personne qu'ils
     * représentent, pas en cartes sœurs : un mandataire n'est pas une partie de plus à l'acte,
     * c'est le mode de comparution de quelqu'un d'autre. Les lister à plat, badgés
     * « mandataire » et détachés, aurait laissé croire à une partie supplémentaire.
     *
     * ⚠️ Un représentant dont le lien n'a pas résolu reste rendu au **premier niveau**, avec son
     * badge. Une personne qui disparaît silencieusement d'un dossier notarial est le pire
     * résultat possible : mieux vaut une carte orpheline, que ReglesRepresentationService
     * signale par ailleurs comme un blocage.
     */
    const representantDe = React.useMemo(() => {
        const parMandant = {};
        for (const p of dossier.parties ?? []) {
            if (p.representation?.representant_id) {
                parMandant[p.id] =
                    (dossier.parties ?? []).find(
                        (x) => x.id === p.representation.representant_id,
                    ) ?? null;
            }
        }
        return parMandant;
    }, [dossier.parties]);

    const partiesRacines = React.useMemo(() => {
        const designes = new Set(
            Object.values(representantDe)
                .filter(Boolean)
                .map((p) => p.id),
        );
        return (dossier.parties ?? []).filter((p) => !designes.has(p.id));
    }, [dossier.parties, representantDe]);

    const questKey = TYPE_ACTE_CODE_MAP[dossier.typeActe?.code];
    const questFields = QUESTIONNAIRES[questKey] ?? [];
    const hasQuestData =
        dossier.questionnaire && Object.keys(dossier.questionnaire).length > 0;

    // `groupFieldsBySection` et non un filtre sur `field.section` : seul le **premier** champ d'une
    // section la porte. Le filtre laissait donc un champ par carte et rangeait tous les autres dans
    // un groupe sans nom, affiché sous la première — l'acquéreur et le bien sous « Vendeur ».
    const sections = groupFieldsBySection(questFields);

    const renderQuestContent = () => {
        if (questFields.length > 0 && hasQuestData) {
            return (
                <div className="space-y-6">
                    {sections.map((sec, i) => {
                        const filled = sec.fields.filter((f) => {
                            const v = dossier.questionnaire[f.id];
                            if (f.type === "repeatable")
                                return Array.isArray(v) && v.length > 0;
                            return v !== undefined && v !== null && v !== "";
                        });
                        if (!filled.length) return null;
                        return (
                            <div key={`${sec.name ?? "_"}-${i}`} className="space-y-3">
                                {sec.name && (
                                    <h4 className="text-xs font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-100 pb-1.5">
                                        {sec.name}
                                    </h4>
                                )}
                                {/* Champs scalaires */}
                                {(() => {
                                    const scalars = filled.filter(
                                        (f) => f.type !== "repeatable",
                                    );
                                    if (!scalars.length) return null;
                                    return (
                                        <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-3">
                                            {scalars.map((field) => (
                                                <div
                                                    key={field.id}
                                                    className="space-y-0.5"
                                                >
                                                    <dt className="text-xs font-semibold uppercase tracking-wider text-slate-400">
                                                        {field.label}
                                                    </dt>
                                                    <dd
                                                        className={cn(
                                                            "text-sm text-slate-800",
                                                            field.mono &&
                                                                "font-ref",
                                                        )}
                                                    >
                                                        {typeof dossier
                                                            .questionnaire[
                                                            field.id
                                                        ] === "boolean"
                                                            ? dossier
                                                                  .questionnaire[
                                                                  field.id
                                                              ]
                                                                ? "Oui"
                                                                : "Non"
                                                            : // Choix multiple (`checkbox_group`) : String() sur un
                                                              // tableau colle les libellés séparés par des virgules.
                                                              Array.isArray(
                                                                    dossier
                                                                        .questionnaire[
                                                                        field.id
                                                                    ],
                                                                )
                                                              ? dossier.questionnaire[
                                                                    field.id
                                                                ].join(" · ")
                                                              : String(
                                                                    dossier
                                                                        .questionnaire[
                                                                        field.id
                                                                    ],
                                                                )}
                                                    </dd>
                                                </div>
                                            ))}
                                        </dl>
                                    );
                                })()}
                                {/* Blocs répétables */}
                                {filled
                                    .filter((f) => f.type === "repeatable")
                                    .map((field) => (
                                        <div key={field.id} className="pt-1">
                                            <p className="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-2">
                                                {field.label}
                                            </p>
                                            <RepeatableGroup
                                                fieldDef={field}
                                                value={
                                                    dossier.questionnaire[
                                                        field.id
                                                    ] ?? []
                                                }
                                                onChange={() => {}}
                                                readOnly
                                            />
                                        </div>
                                    ))}
                            </div>
                        );
                    })}
                </div>
            );
        }

        if (hasQuestData) {
            // Affichage brut quand aucun schéma n'est trouvé
            return (
                <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-4">
                    {Object.entries(dossier.questionnaire)
                        .filter(([, v]) => !Array.isArray(v))
                        .map(([key, value]) => (
                            <div key={key} className="space-y-0.5">
                                <dt className="text-xs font-semibold uppercase tracking-wider text-slate-400">
                                    {key}
                                </dt>
                                <dd className="text-sm text-slate-800">
                                    {typeof value === "boolean"
                                        ? value
                                            ? "Oui"
                                            : "Non"
                                        : String(value)}
                                </dd>
                            </div>
                        ))}
                </dl>
            );
        }

        return (
            <p className="text-sm text-slate-400 italic">
                Questionnaire non renseigné — cliquez sur « Modifier » pour
                saisir les informations.
            </p>
        );
    };

    return (
        <div className="space-y-5">
            {/* En tête de l'onglet : c'est la condition bloquante pour quitter
                l'Édition (DossierStepService::verifierEdition), elle doit être la
                première chose vue — même après réception, pour que l'utilisateur
                sache d'un coup d'œil où en est cette pièce du dossier. */}
            <AccordClientCard dossier={dossier} can={can} />

            {/* Placée avant le questionnaire : pour une modification, savoir de quelle société
                on part et ce que le changement implique conditionne la lecture de tout le reste. */}
            <SocieteEtModificationCard
                societe={societe}
                modificationStatutaire={modificationStatutaire}
            />

            {/* Dossier constitutif — juste après la société, et avant les personnes : c'est la base
                documentaire sur laquelle les actes seront produits. Modifiable à la même condition
                que le questionnaire, donc à l'Initialisation. */}
            {societe && (
                <PiecesConstitutivesCard
                    societe={societe}
                    dossierReference={dossier.reference}
                    modifiable={!!can?.modifierQuestionnaire}
                    // Seule la prop `societe` est rechargée : la fiche dossier est lourde, et
                    // recharger la page entière refermerait les onglets et les aperçus ouverts.
                    onRafraichir={() => router.reload({ only: ["societe"] })}
                />
            )}

            <Card>
                <CardHeader className="pb-3 flex flex-row items-center justify-between">
                    <CardTitle>
                        Fiche dossier — {dossier.typeActe?.label}
                    </CardTitle>
                    <div className="flex items-center gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            className="h-8 gap-1.5"
                            asChild
                        >
                            <a
                                href={`/dossiers/${dossier.reference}/fiche-recueil`}
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                <Download className="h-3.5 w-3.5" />
                                Imprimer / télécharger la fiche
                            </a>
                        </Button>
                        {/* `modifierQuestionnaire` et non `update` : le questionnaire n'est
                            modifiable qu'à l'Initialisation et l'Édition — le modifier plus tard régénérerait les
                            actes sur un contenu que la certification n'a pas vu. La raison est
                            affichée plutôt que le bouton simplement absent. */}
                        {can?.modifierQuestionnaire ? (
                            <Button
                                size="sm"
                                variant="outline"
                                className="h-8 gap-1.5"
                                onClick={onEditQuest}
                            >
                                <PenSquare className="h-3.5 w-3.5" />
                                Modifier le questionnaire
                            </Button>
                        ) : (
                            can?.update && (
                                <span className="text-xs text-slate-400 max-w-[260px] text-right leading-snug">
                                    Questionnaire modifiable uniquement aux
                                    étapes Initialisation et Édition — passez
                                    par le renvoi en correction.
                                </span>
                            )
                        )}
                    </div>
                </CardHeader>
                <CardContent>{renderQuestContent()}</CardContent>
            </Card>

            <Card id={ANCRE_PIECES_PARTIES}>
                <CardHeader className="pb-3 flex flex-row items-center justify-between">
                    <CardTitle className="flex items-center gap-2">
                        <Users className="h-4 w-4 text-seal" />
                        Personnes associées au dossier
                    </CardTitle>
                    {/* « Ajouter une personne » (témoin, accompagnateur…) retiré le 2026-11-26 :
                        une partie sans place dans le questionnaire n'atteint aucun acte ni aucune
                        checklist de pièces, et aucune n'avait été créée. Les personnes entrent
                        désormais par les rôles du questionnaire (« Modifier »). */}
                    {!can?.modifierQuestionnaire && can?.update && (
                        <span className="text-xs text-slate-400 max-w-[240px] text-right leading-snug">
                            Composition de l'acte arrêtée depuis l'Édition.
                        </span>
                    )}
                </CardHeader>
                <CardContent className="space-y-3">
                    {showFocusPiecesBanner && (
                        <div className="flex items-start gap-3 p-3 rounded-lg bg-seal-light border border-seal/30">
                            <AlertTriangle className="h-4 w-4 shrink-0 mt-0.5 text-seal" />
                            <div className="text-sm text-ink">
                                Dossier créé — pensez à téléverser les pièces
                                justificatives
                                {rolesAvecPieces
                                    ? ` de chaque ${rolesAvecPieces}`
                                    : " des personnes"}{" "}
                                ci-dessous avant de faire confirmer le client.
                            </div>
                        </div>
                    )}
                    {!dossier.parties?.length ? (
                        <p className="text-sm text-slate-400 italic py-2">
                            Aucune partie enregistrée.
                        </p>
                    ) : (
                        partiesRacines.map((partie, i) => {
                            const estLibre = !managedRoles.includes(
                                partie.role,
                            );
                            const representant =
                                representantDe[partie.id] ?? null;
                            return (
                                <Card key={i}>
                                    <CardContent className="p-4">
                                        <div className="flex items-start gap-4">
                                            <PartiePhotoAvatar
                                                partie={partie}
                                                canEdit={can?.gererPieces}
                                            />
                                            <div className="flex-1 grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                <div>
                                                    <div className="font-medium text-slate-800">
                                                        {partie.nom}
                                                    </div>
                                                    <Badge
                                                        variant="secondary"
                                                        className="mt-1"
                                                    >
                                                        {String(partie.role ?? "").replace(/_/g, " ")}
                                                    </Badge>
                                                </div>
                                                <div className="space-y-1 text-xs text-slate-500">
                                                    {partie.cni && (
                                                        <div className="flex items-center gap-1.5">
                                                            <FileText className="h-3 w-3 shrink-0" />
                                                            <span className="font-ref">
                                                                {partie.cni}
                                                            </span>
                                                        </div>
                                                    )}
                                                    {partie.telephone && (
                                                        <div className="flex items-center gap-1.5">
                                                            <Phone className="h-3 w-3 shrink-0" />
                                                            {partie.telephone}
                                                        </div>
                                                    )}
                                                    {partie.adresse && (
                                                        <div className="flex items-center gap-1.5">
                                                            <MapPin className="h-3 w-3 shrink-0" />
                                                            {partie.adresse}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                            {/* Une personne déjà connue de l'étude a rarement une seule
                                            pièce à reprendre — les cliquer une à une n'apporte rien. */}
                                            {can?.gererPieces &&
                                                nbReprises(partie) > 0 && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        className="h-8 shrink-0 gap-1.5 border-seal/40 bg-seal-light text-seal-hover hover:border-seal"
                                                        onClick={() =>
                                                            router.post(
                                                                `/parties/${partie.id}/pieces/reprendre-tout`,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                    preserveState: true,
                                                                },
                                                            )
                                                        }
                                                        title="Copier dans ce dossier les pièces déjà fournies par cette personne"
                                                    >
                                                        <CopyCheck className="h-3.5 w-3.5" />
                                                        Reprendre{" "}
                                                        {nbReprises(partie)}{" "}
                                                        pièce
                                                        {nbReprises(partie) > 1
                                                            ? "s"
                                                            : ""}
                                                    </Button>
                                                )}
                                            {can?.modifierQuestionnaire &&
                                                estLibre && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        className="text-slate-300 hover:text-danger shrink-0"
                                                        onClick={() =>
                                                            onSupprimerPersonne(
                                                                partie,
                                                            )
                                                        }
                                                        title="Retirer cette personne"
                                                    >
                                                        <Trash2 className="h-3.5 w-3.5" />
                                                    </Button>
                                                )}
                                        </div>
                                        {partie.piecesChecklist?.length > 0 && (
                                            <div className="mt-3 pt-3 border-t border-slate-100 divide-y divide-slate-50">
                                                {partie.piecesChecklist.map(
                                                    (item) => (
                                                        <PieceGedRow
                                                            key={item.categorie}
                                                            piece={item}
                                                            peutGerer={
                                                                can?.gererPieces
                                                            }
                                                            isPreviewOpen={
                                                                previewPieceKey ===
                                                                `${partie.id}:${item.categorie}`
                                                            }
                                                            onTogglePreview={() =>
                                                                togglePreviewPiece(
                                                                    partie.id,
                                                                    item.categorie,
                                                                )
                                                            }
                                                            uploadUrl={`/parties/${partie.id}/pieces/${item.categorie}/televerser`}
                                                            downloadUrl={`/documents/${item.id}/download`}
                                                            repriseUrl={`/parties/${partie.id}/pieces/${item.categorie}/reprendre`}
                                                        />
                                                    ),
                                                )}
                                            </div>
                                        )}
                                        <PartiePiecesList
                                            partie={partie}
                                            canEdit={can?.gererPieces}
                                            onAjouter={() =>
                                                setPieceModalPartie(partie)
                                            }
                                        />

                                        {/* Le représentant, à l'intérieur de la carte de celui qu'il
                                        représente : ce n'est pas une partie de plus, c'est le mode
                                        de comparution de celle-ci. Il garde sa propre checklist —
                                        sa CNI est sa pièce, la procuration est celle du mandant. */}
                                        {partie.representation && (
                                            <div className="mt-3 border-l-2 border-seal/30 pl-3">
                                                <p className="text-xs text-slate-500">
                                                    {partie.representation
                                                        .representant_id ? (
                                                        <>
                                                            Représenté(e) à
                                                            l'acte par{" "}
                                                            <span className="font-medium text-slate-700">
                                                                {
                                                                    representant?.nom
                                                                }
                                                            </span>{" "}
                                                            —{" "}
                                                            {
                                                                partie
                                                                    .representation
                                                                    .motif_label
                                                            }
                                                        </>
                                                    ) : (
                                                        <span className="text-danger">
                                                            Représentation
                                                            déclarée,
                                                            représentant
                                                            introuvable — à
                                                            corriger avant
                                                            l'édition.
                                                        </span>
                                                    )}
                                                </p>
                                                {partie.representation
                                                    .titre_date && (
                                                    <p className="mt-0.5 text-xs text-slate-400">
                                                        Titre du{" "}
                                                        {
                                                            partie
                                                                .representation
                                                                .titre_date
                                                        }
                                                        {partie.representation
                                                            .titre_autorite
                                                            ? ` — ${partie.representation.titre_autorite}`
                                                            : ""}
                                                    </p>
                                                )}

                                                {representant && (
                                                    <div className="mt-2 rounded-lg border border-slate-100 bg-slate-50/60 p-3">
                                                        <div className="flex items-start gap-3">
                                                            <PartiePhotoAvatar
                                                                partie={
                                                                    representant
                                                                }
                                                                canEdit={
                                                                    can?.gererPieces
                                                                }
                                                            />
                                                            <div className="flex-1">
                                                                <div className="text-sm font-medium text-slate-800">
                                                                    {
                                                                        representant.nom
                                                                    }
                                                                </div>
                                                                <Badge
                                                                    variant="secondary"
                                                                    className="mt-1"
                                                                >
                                                                    {
                                                                        partie
                                                                            .representation
                                                                            .role_label
                                                                    }
                                                                </Badge>
                                                                {representant.cni && (
                                                                    <div className="mt-1 flex items-center gap-1.5 text-xs text-slate-500">
                                                                        <FileText className="h-3 w-3 shrink-0" />
                                                                        <span className="font-ref">
                                                                            {
                                                                                representant.cni
                                                                            }
                                                                        </span>
                                                                    </div>
                                                                )}
                                                            </div>
                                                            {can?.gererPieces &&
                                                                nbReprises(
                                                                    representant,
                                                                ) > 0 && (
                                                                    <Button
                                                                        variant="outline"
                                                                        size="sm"
                                                                        className="h-8 shrink-0 gap-1.5 border-seal/40 bg-seal-light text-seal-hover hover:border-seal"
                                                                        onClick={() =>
                                                                            router.post(
                                                                                `/parties/${representant.id}/pieces/reprendre-tout`,
                                                                                {},
                                                                                {
                                                                                    preserveScroll: true,
                                                                                    preserveState: true,
                                                                                },
                                                                            )
                                                                        }
                                                                        title="Copier dans ce dossier les pièces déjà fournies par cette personne"
                                                                    >
                                                                        <CopyCheck className="h-3.5 w-3.5" />
                                                                        Reprendre{" "}
                                                                        {nbReprises(
                                                                            representant,
                                                                        )}{" "}
                                                                        pièce
                                                                        {nbReprises(
                                                                            representant,
                                                                        ) > 1
                                                                            ? "s"
                                                                            : ""}
                                                                    </Button>
                                                                )}
                                                        </div>

                                                        {representant
                                                            .piecesChecklist
                                                            ?.length > 0 && (
                                                            <div className="mt-2 divide-y divide-slate-100">
                                                                {representant.piecesChecklist.map(
                                                                    (item) => (
                                                                        <PieceGedRow
                                                                            key={
                                                                                item.categorie
                                                                            }
                                                                            piece={
                                                                                item
                                                                            }
                                                                            peutGerer={
                                                                                can?.gererPieces
                                                                            }
                                                                            isPreviewOpen={
                                                                                previewPieceKey ===
                                                                                `${representant.id}:${item.categorie}`
                                                                            }
                                                                            onTogglePreview={() =>
                                                                                togglePreviewPiece(
                                                                                    representant.id,
                                                                                    item.categorie,
                                                                                )
                                                                            }
                                                                            uploadUrl={`/parties/${representant.id}/pieces/${item.categorie}/televerser`}
                                                                            downloadUrl={`/documents/${item.id}/download`}
                                                                            repriseUrl={`/parties/${representant.id}/pieces/${item.categorie}/reprendre`}
                                                                        />
                                                                    ),
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </CardContent>
                                </Card>
                            );
                        })
                    )}
                </CardContent>
            </Card>

            <ModalAjouterPiecePartie
                partie={pieceModalPartie}
                onClose={() => setPieceModalPartie(null)}
            />
        </div>
    );
}

function SignatureTab({ dossier, can }) {
    const [enCours, setEnCours] = useState(null);

    // Une vente a une date par signataire ; les autres actes gardent une date commune au client.
    const lignes = [
        ...(dossier.signataires?.length
            ? dossier.signataires.map((s) => ({
                  cle: s.id,
                  nom: s.nom,
                  qualite: s.qualite,
                  date: s.date,
                  envoi: (date) => ({ signataires: { [s.id]: date } }),
              }))
            : [
                  {
                      cle: "client",
                      nom:
                          dossier.parties?.map((p) => p.nom).join(" & ") ||
                          "Client",
                      qualite: "Partie(s) au dossier",
                      date: dossier.date_signature_client,
                      envoi: (date) => ({ date_signature_client: date }),
                  },
              ]),
        {
            cle: "notaire",
            nom: dossier.notaire?.name || "Notaire",
            qualite: "Notaire instrumentant",
            date: dossier.date_signature_notaire,
            envoi: (date) => ({ date_signature_notaire: date }),
        },
    ];

    return (
        <div className="space-y-5">
            <Card>
                <CardHeader className="pb-3 border-b border-slate-100 flex flex-row justify-between items-center">
                    <div>
                        <CardTitle className="flex items-center gap-2">
                            <FileSignature className="h-4 w-4 text-seal" />
                            Signatures
                        </CardTitle>
                        <p className="text-xs text-slate-500 mt-1">
                            Renseignez les dates de signature pour chaque partie
                            concernée.
                        </p>
                    </div>
                </CardHeader>
                <CardContent className="p-0">
                    <table className="w-full text-sm">
                        <thead className="bg-slate-50 border-b border-slate-100 text-slate-500 text-xs text-left">
                            <tr>
                                <th className="px-6 py-3 font-medium">
                                    Partie
                                </th>
                                <th className="px-6 py-3 font-medium">
                                    Date de signature
                                </th>
                                {can?.enregistrerSignatures && (
                                    <th className="px-6 py-3 font-medium text-right w-32">
                                        Action
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {lignes.map((ligne) => (
                                <tr
                                    key={ligne.cle}
                                    className="hover:bg-slate-50/50 transition-colors"
                                >
                                    <td className="px-6 py-4">
                                        <div className="font-medium text-slate-800">
                                            {ligne.nom}
                                        </div>
                                        <div className="text-xs text-slate-500">
                                            {ligne.qualite}
                                        </div>
                                    </td>
                                    <td className="px-6 py-4">
                                        {ligne.date ? (
                                            <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-green-50 text-green-700 font-medium text-sm">
                                                <CheckCircle2 className="h-4 w-4" />
                                                {isoDateToFR(ligne.date)}
                                            </span>
                                        ) : (
                                            <span className="text-slate-400 italic">
                                                Non renseignée
                                            </span>
                                        )}
                                    </td>
                                    {can?.enregistrerSignatures && (
                                        <td className="px-6 py-4 text-right">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() => setEnCours(ligne)}
                                            >
                                                <CalendarDays className="h-3.5 w-3.5 mr-1.5" />
                                                {ligne.date
                                                    ? "Modifier"
                                                    : "Renseigner"}
                                            </Button>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <ModalSaisieDateSignature
                ligne={enCours}
                onClose={() => setEnCours(null)}
                dossier={dossier}
            />
        </div>
    );
}

function ModalSaisieDateSignature({ ligne, onClose, dossier }) {
    const open = !!ligne;
    const existingDate = ligne?.date;
    const [date, setDate] = useState(existingDate ?? "");
    const [saving, setSaving] = useState(false);

    // Dates ISO : la comparaison de chaînes AAAA-MM-JJ suit l'ordre chronologique.
    const bornes = dossier?.bornesDateSignature;
    const horsBornes = !date || !bornes
        ? null
        : date > bornes.max
          ? "Une date de signature ne peut pas être dans le futur."
          : date < bornes.min
            ? `Une signature ne peut pas précéder la création du dossier (${isoDateToFR(bornes.min)}).`
            : null;

    useEffect(() => {
        if (open) {
            setDate(existingDate ?? "");
        }
    }, [open, existingDate]);

    const submit = (e) => {
        e.preventDefault();
        setSaving(true);
        // Route dédiée : ces deux champs ne sont plus acceptés par la mise à jour
        // générique du dossier, ils ne sont modifiables qu'à l'étape Signature.
        router.patch(
            `/dossiers/${dossier.reference}/signatures`,
            ligne.envoi(date || null),
            {
                preserveScroll: true,
                preserveState: true,
                onError: notifyValidationError,
                onFinish: () => setSaving(false),
                onSuccess: onClose,
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        Date de signature — {ligne?.nom}
                    </DialogTitle>
                </DialogHeader>
                <form onSubmit={submit} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label>Date de signature</Label>
                        {/* Bornes servies par le serveur (Dossier::bornesDateSignature) — les mêmes
                            que sa validation (retour R09, 2026-11-16) : ni future, ni antérieure à
                            la création du dossier. `min`/`max` ne bornent que le calendrier ; une
                            date tapée au clavier est donc aussi contrôlée ici, et le dit. */}
                        <DateField
                            value={isoDateToFR(date)}
                            onValueChange={(val) => setDate(frDateToISO(val))}
                            min={bornes?.min}
                            max={bornes?.max}
                        />
                        {horsBornes && (
                            <p className="flex items-center gap-1 text-xs text-danger">
                                <AlertTriangle className="h-3 w-3 shrink-0" />
                                {horsBornes}
                            </p>
                        )}
                    </div>
                    <div className="flex justify-end gap-2 pt-4 border-t border-slate-100">
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onClose}
                            disabled={saving}
                        >
                            Annuler
                        </Button>
                        <Button
                            type="submit"
                            variant="seal"
                            disabled={saving || date === (existingDate ?? "") || !!horsBornes}
                        >
                            {saving ? "Enregistrement…" : "Enregistrer"}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function BoutonVersionCorrigee({ doc }) {
    const inputRef = useRef(null);
    const [envoi, setEnvoi] = useState(false);

    const deposer = (fichier) => {
        if (!fichier) return;
        setEnvoi(true);
        router.post(
            `/documents/${doc.id}/corriger`,
            { fichier },
            {
                forceFormData: true,
                preserveScroll: true,
                onError: notifyValidationError,
                onFinish: () => {
                    setEnvoi(false);
                    if (inputRef.current) inputRef.current.value = "";
                },
            },
        );
    };

    return (
        <>
            <input
                ref={inputRef}
                type="file"
                accept=".doc,.docx,.odt,.pdf"
                className="hidden"
                onChange={(e) => deposer(e.target.files?.[0])}
            />
            <Button
                variant="ghost"
                size="icon-sm"
                title="Déposer une version corrigée"
                disabled={envoi}
                onClick={() => inputRef.current?.click()}
            >
                <FilePen
                    className={cn(
                        "h-3.5 w-3.5 text-slate-400",
                        envoi && "animate-pulse text-seal",
                    )}
                />
            </Button>
        </>
    );
}

/** Un acte que l'application ne sait pas produire : pourquoi, et de quoi déposer celui de l'étude. */
function ActeAbsent({ acte, reference }) {
    const inputRef = useRef(null);
    const [envoi, setEnvoi] = useState(false);

    const deposer = (fichier) => {
        if (!fichier) return;
        setEnvoi(true);
        // L'acte est déjà au dossier, sans fichier : on lui donne son fichier au lieu d'en ajouter un.
        router.post(
            acte.document_id
                ? `/documents/${acte.document_id}/corriger`
                : `/dossiers/${reference}/documents`,
            acte.document_id
                ? { fichier }
                : { nom: acte.nom, categorie: acte.type_document, fichier },
            {
                forceFormData: true,
                preserveScroll: true,
                onError: notifyValidationError,
                onFinish: () => {
                    setEnvoi(false);
                    if (inputRef.current) inputRef.current.value = "";
                },
            },
        );
    };

    return (
        <li className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div className="min-w-0">
                <p className="text-sm font-medium text-danger-text">{acte.libelle}</p>
                <p className="text-xs text-slate-600">{acte.raison}</p>
            </div>
            <input
                ref={inputRef}
                type="file"
                accept=".doc,.docx,.odt,.pdf"
                className="hidden"
                aria-label={`Déposer ${acte.libelle}`}
                onChange={(e) => deposer(e.target.files?.[0])}
            />
            <Button
                size="sm"
                variant="outline"
                className="shrink-0"
                disabled={envoi}
                onClick={() => inputRef.current?.click()}
            >
                <Upload className="h-3.5 w-3.5" />
                {envoi ? "Envoi…" : "Déposer l'acte"}
            </Button>
        </li>
    );
}

/**
 * L'étude a déposé cet acte, puis le questionnaire a changé : son fichier est gardé, à elle de dire
 * s'il vaut encore. Avec des articles à reprendre, c'est leur confirmation qui répond.
 */
function ActeAVerifier({ doc, typeActeCode }) {
    const [envoi, setEnvoi] = useState(false);
    if (!doc.a_verifier) return null;
    const champs = nommerChamps(doc.reponses_changees, typeActeCode);

    return (
        <div className="mt-2 rounded-md border border-amber-200 bg-warning-bg p-3">
            <p className="text-xs font-medium text-warning-text">
                À vérifier : le questionnaire a changé
            </p>
            <p className="mt-1 text-xs text-slate-700">
                Votre fichier a été gardé.
                {champs.length > 0 ? ` Réponses changées depuis son dépôt : ${champs.join(", ")}.` : " Comparez-le au questionnaire."}
            </p>
            {doc.peut_corriger && !doc.articles_a_reprendre?.length && (
                <Button
                    size="sm"
                    variant="outline"
                    className="mt-2"
                    disabled={envoi}
                    onClick={() => {
                        setEnvoi(true);
                        router.post(`/documents/${doc.id}/verifier`, {}, {
                            preserveScroll: true,
                            onError: notifyValidationError,
                            onFinish: () => setEnvoi(false),
                        });
                    }}
                >
                    Le fichier est toujours bon
                </Button>
            )}
        </div>
    );
}

/** Faire revenir une version antérieure de l'acte. L'actuelle reste dans la liste : rien n'est effacé. */
function BoutonRecuperer({ doc }) {
    const [ouvert, setOuvert] = useState(false);
    const [envoi, setEnvoi] = useState(false);
    if (!doc.versions_recuperables?.length) return null;

    const recuperer = (version) => {
        setEnvoi(true);
        router.post(`/documents/${doc.id}/restaurer`, { version_id: version.id }, {
            preserveScroll: true,
            onSuccess: () => setOuvert(false),
            onError: notifyValidationError,
            onFinish: () => setEnvoi(false),
        });
    };

    return (
        <>
            <Button variant="ghost" size="icon-sm" title="Récupérer une version précédente" onClick={() => setOuvert(true)}>
                <History className="h-3.5 w-3.5 text-slate-400" />
            </Button>
            <Dialog open={ouvert} onOpenChange={setOuvert}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Récupérer une version précédente</DialogTitle>
                    </DialogHeader>
                    <p className="text-sm text-slate-600">
                        {doc.nom_affiche ?? doc.nom} — la version {doc.version} est en place. Elle restera récupérable.
                    </p>
                    <ul className="max-h-80 divide-y divide-slate-100 overflow-y-auto">
                        {doc.versions_recuperables.map((v) => (
                            <li key={v.id} className="flex items-center justify-between gap-3 py-2">
                                <div className="min-w-0 text-sm">
                                    <p className="font-medium text-slate-800">
                                        Version {v.numero} — {v.deposee ? "déposée par l'étude" : "produite par l'application"}
                                    </p>
                                    <p className="text-xs text-slate-500">{[v.date, v.par].filter(Boolean).join(" · ")}</p>
                                </div>
                                <Button size="sm" variant="outline" disabled={envoi} onClick={() => recuperer(v)}>
                                    Récupérer
                                </Button>
                            </li>
                        ))}
                    </ul>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** Articles des statuts que l'application ne sait pas réécrire : la liste, et la confirmation. */
function ArticlesAReprendre({ doc }) {
    const [envoi, setEnvoi] = useState(false);
    if (!doc.articles_a_reprendre?.length) return null;

    return (
        <div className="mt-2 rounded-md border border-red-200 bg-danger-bg p-3">
            <p className="text-xs font-medium text-danger-text">
                À compléter à la main avant la certification
            </p>
            <ul className="mt-1 list-disc space-y-0.5 pl-4 text-xs text-slate-700">
                {doc.articles_a_reprendre.map((a) => (
                    <li key={`${a.article}-${a.modification}`}>
                        <span className="font-medium">{a.article}</span> — {a.modification}
                        {a.valeur ? ` : ${a.valeur}` : ""}
                    </li>
                ))}
            </ul>
            {doc.peut_corriger && (
                <Button
                    size="sm"
                    variant="outline"
                    className="mt-2"
                    disabled={envoi}
                    onClick={() => {
                        setEnvoi(true);
                        router.post(
                            `/documents/${doc.id}/confirmer-articles`,
                            {},
                            {
                                preserveScroll: true,
                                onError: notifyValidationError,
                                onFinish: () => setEnvoi(false),
                            },
                        );
                    }}
                >
                    J'ai déposé la version corrigée
                </Button>
            )}
        </div>
    );
}

function UploadSigneButton({ doc }) {
    const inputRef = useRef(null);
    const [uploading, setUploading] = useState(false);

    const handleFile = (file) => {
        if (!file) return;

        const ALLOWED_EXTS = [".pdf", ".jpg", ".jpeg", ".png", ".doc", ".docx"];
        const MAX_SIZE_MB = 20;
        const ext = "." + file.name.split(".").pop().toLowerCase();

        if (!ALLOWED_EXTS.includes(ext)) {
            alert(
                `Le format du fichier "${file.name}" n'est pas autorisé.\nFormats acceptés : PDF, JPG, PNG, DOC, DOCX.`,
            );
            if (inputRef.current) inputRef.current.value = "";
            return;
        }
        if (file.size > MAX_SIZE_MB * 1024 * 1024) {
            alert(
                `Le fichier "${file.name}" est trop volumineux (${(file.size / (1024 * 1024)).toFixed(1)} Mo). Max : ${MAX_SIZE_MB} Mo.`,
            );
            if (inputRef.current) inputRef.current.value = "";
            return;
        }

        setUploading(true);
        router.post(
            doc.url_televerser_signe,
            { fichier: file },
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onError: notifyValidationError,
                onFinish: () => setUploading(false),
            },
        );
    };

    return (
        <>
            <input
                ref={inputRef}
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                className="hidden"
                onChange={(e) => handleFile(e.target.files?.[0])}
            />
            <Button
                variant="outline"
                size="sm"
                className="h-7 gap-1 text-xs"
                onClick={() => inputRef.current?.click()}
                disabled={uploading}
            >
                <Upload className="h-3 w-3" />
                {uploading ? "Envoi…" : "Déposer version signée/cachetée"}
            </Button>
        </>
    );
}

function DocumentsTab({
    dossier,
    reference,
    etape,
    can,
    avancing,
    onSubmitRevision,
    onEditQuest,
    onDepotFoncier,
}) {
    // Aperçu déplié sous la ligne du document, et non dans le panneau de pied de page.
    const apercu = useApercuEnLigne();

    const [confirmState, setConfirmState] = useState(null);
    const [generating, setGenerating] = useState(false);
    const [depotActe, setDepotActe] = useState(false);
    // Historique des versions retiré le 2026-11-17, à la demande de l'étude : sa restauration
    // d'une version antérieure contredisait le retrait de la régénération (R10). Les versions
    // restent en base — chaque correction en crée une —, elles ne se consultent plus ici.

    // Verdicts de certification par document — sert à signaler directement dans cette
    // liste quels actes ont été renvoyés en correction, sans devoir aller consulter
    // l'onglet Certification pour le savoir. Un point "périmé" (perime=true) a déjà
    // été régénéré depuis le renvoi — le commentaire reste affiché (contexte) mais en
    // atténué, distinct des corrections encore à traiter.
    const revisionPointByDoc = {};
    (dossier.revision?.points ?? []).forEach((p) => {
        revisionPointByDoc[String(p.point_id)] = p;
    });
    const docsACorreiger = (dossier.documents ?? []).filter(
        (doc) =>
            revisionPointByDoc[String(doc.id)]?.etat === "a_corriger" &&
            !revisionPointByDoc[String(doc.id)]?.perime,
    );
    const docsCorrigesEnAttente = (dossier.documents ?? []).filter(
        (doc) =>
            revisionPointByDoc[String(doc.id)]?.etat === "a_corriger" &&
            revisionPointByDoc[String(doc.id)]?.perime,
    );

    const handleGenererModeles = () => {
        setGenerating(true);
        router.post(
            `/dossiers/${reference}/generer-documents`,
            {},
            {
                onFinish: () => setGenerating(false),
            },
        );
    };

    const supprimer = (doc) => {
        setConfirmState({
            title: `Supprimer "${doc.nom}" ?`,
            description: "Ce document sera définitivement supprimé.",
            confirmLabel: "Supprimer",
            variant: "destructive",
            onConfirm: () =>
                router.delete(`/documents/${doc.id}`, {
                    preserveState: true,
                    onError: notifyValidationError,
                }),
        });
    };

    return (
        <Card>
            <CardHeader className="pb-3 flex flex-row items-center justify-between">
                <CardTitle>Actes &amp; documents</CardTitle>
                <div className="flex items-center gap-2">
                    {/* Sans modèle actif, « Générer » ne produit rien et l'étape Édition exige
                        pourtant au moins un acte : le dépôt manuel est la seule issue. La route
                        serveur existait déjà, seule cette entrée manquait. */}
                    {can?.genererDocuments && (
                        <Button
                            size="sm"
                            variant="outline"
                            className="h-8 gap-1"
                            onClick={() => setDepotActe(true)}
                        >
                            <Upload className="h-3.5 w-3.5" />
                            Déposer un acte
                        </Button>
                    )}
                    {/* « Générer depuis les modèles » retiré d'ici le 2026-11-16 : affiché en
                        permanence avec l'icône de rafraîchissement, il se lisait comme la
                        régénération supprimée au lot 2 (R10), alors qu'il ne produit que les actes
                        manquants. Il ne reste offert que là où il sert — l'encart des actes
                        manquants et la liste vide, ci-dessous. */}
                </div>
            </CardHeader>
            <CardContent className="px-0 pb-0">
                {docsACorreiger.length > 0 && (
                    <div className="mx-5 mt-1 mb-4 p-4 rounded-lg bg-danger-bg border border-red-200 flex flex-col sm:flex-row sm:items-start gap-3">
                        <AlertTriangle className="h-4 w-4 shrink-0 mt-0.5 text-danger-text" />
                        <div className="flex-1 min-w-0">
                            <p className="text-sm font-medium text-danger-text">
                                {docsACorreiger.length} document
                                {docsACorreiger.length > 1 ? "s" : ""} renvoyé
                                {docsACorreiger.length > 1 ? "s" : ""} en
                                correction par le certificateur
                            </p>
                            <ul className="mt-1.5 space-y-1">
                                {docsACorreiger.map((doc) => (
                                    <li
                                        key={doc.id}
                                        className="text-xs text-danger-text/80"
                                    >
                                        <span className="font-medium">
                                            {doc.nom}
                                        </span>
                                        {revisionPointByDoc[String(doc.id)]
                                            ?.commentaire && (
                                            <>
                                                {" "}
                                                —{" "}
                                                {
                                                    revisionPointByDoc[
                                                        String(doc.id)
                                                    ].commentaire
                                                }
                                            </>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </div>
                        {can?.modifierQuestionnaire && (
                            <Button
                                size="sm"
                                variant="warning"
                                className="shrink-0"
                                onClick={onEditQuest}
                            >
                                <PenSquare className="h-3.5 w-3.5" />
                                Modifier le questionnaire
                            </Button>
                        )}
                    </div>
                )}
                {docsCorrigesEnAttente.length > 0 && (
                    <div className="mx-5 mt-1 mb-4 p-4 rounded-lg bg-slate-50 border border-slate-200 flex flex-col sm:flex-row sm:items-start gap-3">
                        <Clock className="h-4 w-4 shrink-0 mt-0.5 text-slate-400" />
                        <div className="flex-1 min-w-0">
                            <p className="text-sm font-medium text-slate-600">
                                {docsCorrigesEnAttente.length} document
                                {docsCorrigesEnAttente.length > 1 ? "s" : ""}{" "}
                                corrigé
                                {docsCorrigesEnAttente.length > 1 ? "s" : ""} —
                                en attente de re-soumission à la certification
                            </p>
                            <ul className="mt-1.5 space-y-1">
                                {docsCorrigesEnAttente.map((doc) => (
                                    <li
                                        key={doc.id}
                                        className="text-xs text-slate-500"
                                    >
                                        <span className="font-medium">
                                            {doc.nom}
                                        </span>
                                        {revisionPointByDoc[String(doc.id)]
                                            ?.commentaire && (
                                            <>
                                                {" "}
                                                —{" "}
                                                <span className="italic">
                                                    ancien commentaire :{" "}
                                                    {
                                                        revisionPointByDoc[
                                                            String(doc.id)
                                                        ].commentaire
                                                    }
                                                </span>
                                            </>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                )}
                <DocumentsVente dossier={dossier} reference={reference} can={can} />
                <ChampsManquantsVente
                    dossier={dossier}
                    reference={reference}
                    onCompleter={can?.modifierQuestionnaire ? onEditQuest : null}
                    onDepot={onDepotFoncier}
                    className="mx-5 mb-4"
                />
                {/* Actes que la configuration prévoit et qui manquent au dossier. Corriger un
                    rattachement de gabarit ne réveille pas les dossiers existants — une correction
                    ne doit pas modifier en silence les dossiers d'autres clercs — mais sans cet
                    encart, l'acte manquant restait invisible tant qu'on ne le cherchait pas. */}
                {(dossier.actesManquants?.length ?? 0) > 0 && (
                    <div className="mx-5 mt-1 mb-4 flex flex-col gap-3 rounded-lg border border-amber-200 bg-warning-bg p-4 sm:flex-row sm:items-start">
                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-warning-text" />
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium text-warning-text">
                                {dossier.actesManquants.length} acte
                                {dossier.actesManquants.length > 1 ? "s" : ""}{" "}
                                prévu
                                {dossier.actesManquants.length > 1 ? "s" : ""}{" "}
                                par la configuration{" "}
                                {dossier.actesManquants.length > 1
                                    ? "ne sont"
                                    : "n'est"}{" "}
                                pas au dossier
                            </p>
                            <ul className="mt-1.5 space-y-0.5">
                                {dossier.actesManquants.map((a) => (
                                    <li
                                        key={a.nom}
                                        className="text-xs text-warning-text"
                                    >
                                        {a.nom}{" "}
                                        <span className="text-slate-400">
                                            — {a.type_document}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <Button
                            size="sm"
                            variant="warning"
                            className="shrink-0"
                            onClick={handleGenererModeles}
                            disabled={generating}
                        >
                            {/* Icône « ajouter » et non « rafraîchir » : ce bouton crée ce qui
                                manque, il ne régénère rien (2026-11-16). */}
                            <FilePlus
                                className={cn(
                                    "h-3.5 w-3.5",
                                    generating && "animate-pulse",
                                )}
                            />
                            {generating
                                ? "Génération…"
                                : "Produire les actes manquants"}
                        </Button>
                    </div>
                )}
                {/* Ce que l'application ne sait pas produire : sans cet encart, un procès-verbal sans
                    modèle manquait au dossier sans que rien ne le dise (2026-12-30). */}
                {(dossier.actesAbsents?.length ?? 0) > 0 && (
                    <div className="mx-5 mt-1 mb-4 rounded-lg border border-red-200 bg-danger-bg p-4">
                        <p className="text-sm font-medium text-danger-text">
                            Actes requis absents du dossier
                        </p>
                        <ul className="mt-3 space-y-3">
                            {dossier.actesAbsents.map((a) => (
                                <ActeAbsent key={a.nom} acte={a} reference={reference} />
                            ))}
                        </ul>
                    </div>
                )}
                {!dossier.documents?.length ? (
                    <div className="px-5 py-10 text-center">
                        <FileText className="h-10 w-10 text-slate-200 mx-auto mb-3" />
                        <p className="text-sm text-slate-400">
                            Aucun document pour ce dossier.
                        </p>
                        {can?.genererDocuments && (
                            <Button
                                size="sm"
                                variant="outline"
                                className="mt-4"
                                onClick={handleGenererModeles}
                                disabled={generating}
                            >
                                <FilePlus
                                    className={cn(
                                        "h-3.5 w-3.5",
                                        generating && "animate-pulse",
                                    )}
                                />
                                {generating
                                    ? "Génération…"
                                    : "Générer depuis les modèles"}
                            </Button>
                        )}
                    </div>
                ) : (
                    <table className="w-full table-notarial">
                        <thead>
                            <tr>
                                <th className="pl-5">Document</th>
                                <th>Type</th>
                                <th className="pr-5">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {dossier.documents.map((doc) => {
                                const pointDoc =
                                    revisionPointByDoc[String(doc.id)];
                                const aCorreiger =
                                    pointDoc?.etat === "a_corriger" &&
                                    !pointDoc?.perime;
                                const corrigeEnAttente =
                                    pointDoc?.etat === "a_corriger" &&
                                    pointDoc?.perime;
                                return (
                                    <React.Fragment key={doc.id}>
                                        <tr>
                                            <td className="pl-5">
                                                <div className="flex items-center gap-2">
                                                    <FileText className="h-3.5 w-3.5 text-slate-400 shrink-0" />
                                                    <div>
                                                        <div className="flex items-center gap-1.5 flex-wrap">
                                                            <span className="text-sm text-slate-800">
                                                                {doc.nom_affiche ?? doc.nom}
                                                            </span>
                                                            {doc.version && (
                                                                <span className="text-[10px] text-slate-400">
                                                                    v
                                                                    {
                                                                        doc.version
                                                                    }
                                                                </span>
                                                            )}
                                                            {doc.numero_etude && (
                                                                <span
                                                                    className="font-ref text-[10px] text-slate-500"
                                                                    title="Numéro de l'étude : qui a généré l'acte, l'année, son rang"
                                                                >
                                                                    {doc.numero_etude}
                                                                </span>
                                                            )}
                                                            {doc.numero_etude &&
                                                                !doc.numero_etude_appose &&
                                                                !doc.est_signe_cachete && (
                                                                    <Badge
                                                                        variant="warning"
                                                                        title="Ce fichier n'est pas un document Word : le numéro n'a pas pu y être imprimé."
                                                                    >
                                                                        Numéro à
                                                                        porter à
                                                                        la main
                                                                    </Badge>
                                                                )}
                                                            {doc.est_vierge && (
                                                                <Badge
                                                                    variant="danger"
                                                                    title="Le modèle de cet acte est absent ou illisible : aucun fichier n'a été produit. Chargez le modèle dans « Modèles d'actes », ou déposez l'acte établi à la main."
                                                                >
                                                                    <AlertTriangle className="h-3 w-3" />
                                                                    Modèle à
                                                                    téléverser
                                                                </Badge>
                                                            )}
                                                            <ChampsVides
                                                                champs={doc.champs_vides}
                                                                typeActeCode={dossier.typeActe?.code}
                                                                onCompleter={can?.modifierQuestionnaire ? onEditQuest : null}
                                                                onDepot={onDepotFoncier}
                                                            />
                                                            <ActeAVerifier doc={doc} typeActeCode={dossier.typeActe?.code} />
                                                            <ArticlesAReprendre doc={doc} />
                                                            {aCorreiger && (
                                                                <Badge
                                                                    variant="danger"
                                                                    title={
                                                                        pointDoc?.commentaire ||
                                                                        ""
                                                                    }
                                                                >
                                                                    <AlertTriangle className="h-3 w-3" />
                                                                    À corriger
                                                                </Badge>
                                                            )}
                                                            {corrigeEnAttente && (
                                                                <Badge
                                                                    variant="secondary"
                                                                    title={
                                                                        pointDoc?.commentaire
                                                                            ? `Ancien commentaire : ${pointDoc.commentaire}`
                                                                            : ""
                                                                    }
                                                                >
                                                                    <Clock className="h-3 w-3" />
                                                                    En attente
                                                                    de
                                                                    re-soumission
                                                                </Badge>
                                                            )}
                                                            {doc.est_signe_cachete && (
                                                                <span title="Verrouillé (signé/cacheté) — voir l'onglet Archivage">
                                                                    <Lock className="h-3 w-3 text-success" />
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="text-xs text-slate-500">
                                                {doc.typeDocLabel ??
                                                    doc.categorie}
                                            </td>
                                            <td className="pr-5">
                                                <div className="flex items-center gap-1 justify-end flex-wrap">
                                                    {doc.chemin_fichier && (
                                                        <>
                                                            <Button
                                                                variant="ghost"
                                                                size="icon-sm"
                                                                title="Prévisualiser"
                                                                onClick={() =>
                                                                    apercu.basculer(
                                                                        `doc-${doc.id}`,
                                                                    )
                                                                }
                                                            >
                                                                <Eye className="h-3.5 w-3.5" />
                                                            </Button>
                                                            <Button
                                                                variant="ghost"
                                                                size="icon-sm"
                                                                title="Télécharger"
                                                                onClick={() =>
                                                                    telechargerFichier(
                                                                        `/documents/${doc.id}/download`,
                                                                    )
                                                                }
                                                            >
                                                                <Download className="h-3.5 w-3.5" />
                                                            </Button>
                                                        </>
                                                    )}
                                                    {/* « Régénérer » retiré (retour R10, 2026-11-16) : il
                                                        repartait du modèle et écrasait une correction faite
                                                        à la main. Corriger = déposer la version retravaillée
                                                        (R19). Les droits viennent du serveur, par document
                                                        (DocumentFichierPolicy) — plus de `can.*` global. */}
                                                    {doc.peut_corriger && (
                                                        <BoutonVersionCorrigee
                                                            doc={doc}
                                                        />
                                                    )}
                                                    <BoutonRecuperer doc={doc} />
                                                    {doc.peut_supprimer && (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon-sm"
                                                            className="text-slate-300 hover:text-red-500"
                                                            onClick={() =>
                                                                supprimer(doc)
                                                            }
                                                            title="Supprimer"
                                                        >
                                                            <Trash2 className="h-3.5 w-3.5" />
                                                        </Button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                        {/* Dans un tableau, l'aperçu doit occuper sa propre ligne
                                        sur toute la largeur — colSpan={3} suit les trois
                                        colonnes de l'en-tête. */}
                                        {apercu.estOuvert(`doc-${doc.id}`) &&
                                            doc.has_file && (
                                                <tr>
                                                    <td
                                                        colSpan={3}
                                                        className="px-5 pb-3"
                                                    >
                                                        <ApercuSousLigne
                                                            ouvert
                                                            doc={doc}
                                                            previewUrl={
                                                                doc.url_preview
                                                            }
                                                            downloadUrl={
                                                                doc.url_download
                                                            }
                                                            onFermer={
                                                                apercu.fermer
                                                            }
                                                        />
                                                    </td>
                                                </tr>
                                            )}
                                    </React.Fragment>
                                );
                            })}
                        </tbody>
                    </table>
                )}
                {can?.avancer && etape === "edition" && (
                    <div className="px-5 py-3 border-t border-slate-100">
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={onSubmitRevision}
                            disabled={avancing}
                        >
                            <Send className="h-3.5 w-3.5" />
                            {avancing ? "Envoi…" : "Soumettre à certification"}
                        </Button>
                    </div>
                )}
            </CardContent>
            <ConfirmDialog
                open={!!confirmState}
                onClose={() => setConfirmState(null)}
                title={confirmState?.title ?? ""}
                description={confirmState?.description}
                confirmLabel={confirmState?.confirmLabel}
                variant={confirmState?.variant}
                onConfirm={confirmState?.onConfirm ?? (() => {})}
            />
            <ModalDeposerActe
                dossier={dossier}
                ouvert={depotActe}
                onClose={() => setDepotActe(false)}
            />
        </Card>
    );
}

/**
 * Dépôt manuel d'un acte au dossier.
 *
 * L'étape Édition exige au moins un acte pour être franchie, et n'offrait que « Générer depuis les
 * modèles » : un dossier dont aucun modèle n'est actif — le cas de toutes les modifications de
 * statuts tant que les gabarits ne sont pas fournis — restait bloqué sans recours.
 * `DocumentController::store` et sa route existaient déjà : seule cette entrée manquait.
 */
function ModalDeposerActe({ dossier, ouvert, onClose }) {
    const [nom, setNom] = useState("");
    const [categorie, setCategorie] = useState("acte_principal");
    const [fichier, setFichier] = useState(null);
    const [envoi, setEnvoi] = useState(false);

    const fermer = () => {
        setNom("");
        setCategorie("acte_principal");
        setFichier(null);
        onClose();
    };

    const soumettre = (e) => {
        e.preventDefault();
        setEnvoi(true);
        router.post(
            `/dossiers/${dossier.reference}/documents`,
            { nom, categorie, fichier },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: fermer,
                onError: notifyValidationError,
                onFinish: () => setEnvoi(false),
            },
        );
    };

    return (
        <Dialog open={ouvert} onOpenChange={(o) => !o && fermer()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Déposer un acte</DialogTitle>
                </DialogHeader>
                <form onSubmit={soumettre} className="space-y-4">
                    <div>
                        <Label htmlFor="acte-nom">Nom de l'acte</Label>
                        <Input
                            id="acte-nom"
                            value={nom}
                            onChange={(e) => setNom(e.target.value)}
                            placeholder="Procès-verbal de l'assemblée"
                            required
                            className="mt-1"
                        />
                    </div>
                    <div>
                        <Label htmlFor="acte-categorie">Catégorie</Label>
                        <select
                            id="acte-categorie"
                            value={categorie}
                            onChange={(e) => setCategorie(e.target.value)}
                            className="mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm"
                        >
                            <option value="acte_principal">
                                Acte principal
                            </option>
                            <option value="procuration">Procuration</option>
                            <option value="pv_societe">Procès-verbal d'une société</option>
                            {dossier.documentsVente && (
                                <option value="pv_conseil_famille">Procès-verbal de conseil de famille</option>
                            )}
                            <option value="annexe">Annexe</option>
                            <option value="procedure">Procédure</option>
                            <option value="lettre">Lettre</option>
                            <option value="recepisse">Récépissé</option>
                        </select>
                    </div>
                    <div>
                        <Label htmlFor="acte-fichier">Fichier</Label>
                        <Input
                            id="acte-fichier"
                            type="file"
                            accept=".pdf,.doc,.docx,.odt,.xlsx,.xls"
                            onChange={(e) =>
                                setFichier(e.target.files?.[0] ?? null)
                            }
                            className="mt-1"
                        />
                        <p className="mt-1 text-xs text-slate-400">
                            Facultatif — un acte peut être créé maintenant et
                            son fichier déposé plus tard.
                        </p>
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="ghost" onClick={fermer}>
                            Annuler
                        </Button>
                        <Button type="submit" disabled={envoi || !nom.trim()}>
                            {envoi ? "Dépôt…" : "Déposer"}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

const revisionStatutColors = Object.fromEntries(
    Object.entries(REVISION_STATUT_META).map(([key, meta]) => [
        key,
        meta.badge,
    ]),
);

const revisionStatutLabels = Object.fromEntries(
    Object.entries(REVISION_STATUT_META).map(([key, meta]) => [
        key,
        meta.label,
    ]),
);

function FormaliteCardDossier({ f, peutGerer }) {
    const [showPieces, setShowPieces] = useState(false);
    const [confirmState, setConfirmState] = useState(null);
    const [depotOpen, setDepotOpen] = useState(false);
    const [retourOpen, setRetourOpen] = useState(false);
    const [previewPieceId, setPreviewPieceId] = useState(null);
    const pieces = f.pieces ?? [];
    const fournis = pieces.filter((p) => p.est_fourni).length;

    const patch = (data) =>
        router.patch(`/formalites/${f.id}`, data, {
            preserveState: true,
            onError: notifyValidationError,
        });

    const handleTogglePreview = (p) =>
        setPreviewPieceId((id) => (id === p.id ? null : p.id));
    const handleSupprimer = () =>
        setConfirmState({
            title: `Supprimer la formalité ${f.libelle || f.organismeLabel} ?`,
            description: "Cette action est irréversible.",
            confirmLabel: "Supprimer",
            variant: "destructive",
            onConfirm: () =>
                router.delete(`/formalites/${f.id}`, {
                    preserveState: true,
                    onError: notifyValidationError,
                }),
        });

    const meta =
        FORMALITE_STATUT_META[f.statut] ?? FORMALITE_STATUT_META.a_deposer;
    const peutDeposer = f.statut === "a_deposer" || f.statut === "rejete";

    return (
        <>
            <ConfirmDialog
                open={!!confirmState}
                onClose={() => setConfirmState(null)}
                title={confirmState?.title ?? ""}
                description={confirmState?.description}
                confirmLabel={confirmState?.confirmLabel}
                variant={confirmState?.variant}
                onConfirm={confirmState?.onConfirm ?? (() => {})}
            />
            <ModalDepotFormalite
                open={depotOpen}
                onClose={() => setDepotOpen(false)}
                formalite={f}
            />
            <ModalRetourFormalite
                open={retourOpen}
                onClose={() => setRetourOpen(false)}
                formalite={f}
            />
            <Card
                className={cn(
                    "border-l-4",
                    f.estDepassee && "border-l-danger",
                    !f.estDepassee &&
                        f.statut === "retour_recu" &&
                        "border-l-success",
                    !f.estDepassee &&
                        (f.statut === "depose" || f.statut === "en_attente") &&
                        "border-l-blue-400",
                    !f.estDepassee &&
                        f.statut === "a_deposer" &&
                        "border-l-slate-200",
                    !f.estDepassee &&
                        f.statut === "rejete" &&
                        "border-l-danger",
                )}
            >
                <CardContent className="p-4">
                    {/* Ligne organisme + badge statut */}
                    <div className="flex items-start justify-between gap-3">
                        <div>
                            <div className="font-medium text-slate-800 flex items-center gap-1.5">
                                {f.ordre && (
                                    <span className="text-[10px] text-slate-400 font-ref">
                                        Ordre {f.ordre}
                                    </span>
                                )}
                                <span
                                    className={cn(
                                        "text-[10px] font-medium px-1.5 py-0.5 rounded border",
                                        organismeBadgeClass(f.organisme),
                                    )}
                                >
                                    {organismeShortLabel(
                                        f.organisme,
                                        f.organismeLabel,
                                    )}
                                </span>
                                {f.libelle}
                                {f.estDepassee && (
                                    <AlertTriangle className="h-3.5 w-3.5 text-danger" />
                                )}
                            </div>
                            {f.montant_calcule > 0 && (
                                <div className="text-xs text-slate-500 font-ref mt-0.5">
                                    {Number(f.montant_calcule).toLocaleString(
                                        "fr-GN",
                                    )}{" "}
                                    GNF
                                    {f.montant_paye != null &&
                                        ` payé${f.numero_recepisse ? ` · Reçu ${f.numero_recepisse}` : ""}`}
                                </div>
                            )}
                            {f.echeance_at && (
                                <div
                                    className={cn(
                                        "text-xs mt-0.5 flex items-center gap-1",
                                        f.estDepassee
                                            ? "text-danger-text font-medium"
                                            : "text-slate-400",
                                    )}
                                >
                                    <Clock className="h-3 w-3" />
                                    Échéance{" "}
                                    {new Date(f.echeance_at).toLocaleDateString(
                                        "fr-FR",
                                    )}
                                    {f.estDepassee && " — dépassée"}
                                </div>
                            )}
                            {f.estBloquee && (
                                <div className="text-xs mt-1 flex items-center gap-1 text-slate-500">
                                    <Lock className="h-3 w-3" />
                                    Attend : {f.dependDeLabel} — se débloquera
                                    automatiquement à la réception
                                </div>
                            )}
                        </div>
                        <span
                            className={cn(
                                "shrink-0 inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium border",
                                meta.badge,
                            )}
                        >
                            {f.estBloquee ? "Bloqué" : meta.label}
                        </span>
                    </div>

                    {/* Pièces attendues au RETOUR de l'organisme, pas au dépôt : masquées tant
                    que la formalité n'a pas été déposée. Les afficher dès « à déposer »
                    laissait croire qu'il fallait les téléverser avant d'aller à l'organisme.
                    `rejete` compte comme déposé — la formalité a fait l'aller-retour. */}
                    {pieces.length > 0 && f.statut !== "a_deposer" && (
                        <div className="mt-3 border-t border-slate-100 pt-2">
                            <button
                                type="button"
                                onClick={() => setShowPieces((v) => !v)}
                                className="flex items-center gap-2 w-full text-left group"
                            >
                                <span className="text-xs text-slate-500 group-hover:text-ink transition-colors">
                                    Pièces : {fournis}/{pieces.length}
                                </span>
                                <div className="flex-1 h-1 bg-slate-100 rounded-full overflow-hidden">
                                    <div
                                        className="h-full bg-success rounded-full transition-all"
                                        style={{
                                            width: `${pieces.length ? (fournis / pieces.length) * 100 : 0}%`,
                                        }}
                                    />
                                </div>
                                <span className="text-[10px] text-slate-400">
                                    {showPieces ? "▲" : "▼"}
                                </span>
                            </button>
                            {showPieces && (
                                <div className="mt-1 divide-y divide-slate-50">
                                    {pieces.map((p) => (
                                        <PieceGedRow
                                            key={p.id}
                                            piece={p}
                                            peutGerer={peutGerer}
                                            isPreviewOpen={
                                                previewPieceId === p.id
                                            }
                                            onTogglePreview={
                                                handleTogglePreview
                                            }
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                    )}

                    {/* Boutons d'action */}
                    {peutGerer && (
                        <div className="mt-3 pt-2 border-t border-slate-100 flex items-center gap-2 flex-wrap">
                            {peutDeposer && !f.estBloquee && (
                                <Button
                                    size="sm"
                                    variant="seal"
                                    className="h-7 text-xs gap-1"
                                    onClick={() => setDepotOpen(true)}
                                >
                                    <Upload className="h-3.5 w-3.5" />{" "}
                                    {f.statut === "rejete"
                                        ? "Redéposer"
                                        : "Marquer le dépôt"}
                                </Button>
                            )}
                            {(f.statut === "depose" ||
                                f.statut === "en_attente") && (
                                <Button
                                    size="sm"
                                    variant={
                                        f.estDepassee
                                            ? "destructive"
                                            : "outline"
                                    }
                                    className={cn(
                                        "h-7 text-xs gap-1",
                                        !f.estDepassee &&
                                            "border-green-300 text-green-700 hover:bg-green-50",
                                    )}
                                    onClick={() => setRetourOpen(true)}
                                >
                                    <MailCheck className="h-3.5 w-3.5" />{" "}
                                    Enregistrer un retour
                                </Button>
                            )}
                            <div className="flex-1" />
                            <Button
                                size="icon-sm"
                                variant="ghost"
                                className="text-slate-300 hover:text-red-500"
                                onClick={handleSupprimer}
                                title="Supprimer cette formalité"
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        </div>
                    )}
                </CardContent>
            </Card>
        </>
    );
}

function FormalitesTab({ dossier, reference, can }) {
    const peutGerer = can?.gererFormalites;
    const formalites = dossier.formalites ?? [];

    const termine = formalites.filter((f) => f.statut === "retour_recu").length;
    const retard = formalites.filter(
        (f) => f.estDepassee && f.statut !== "retour_recu",
    ).length;
    const bloque = formalites.filter((f) => f.estBloquee).length;
    const aDeposer = formalites.filter(
        (f) =>
            (f.statut === "a_deposer" || f.statut === "rejete") &&
            !f.estBloquee &&
            !f.estDepassee,
    ).length;

    const fraisEstimes = formalites.reduce(
        (sum, f) => sum + (f.montant_calcule || 0),
        0,
    );
    const dejaPayes = formalites.reduce(
        (sum, f) => sum + (f.montant_paye || 0),
        0,
    );
    const resteAPayer = Math.max(0, fraisEstimes - dejaPayes);
    const progression = formalites.length
        ? Math.round((termine / formalites.length) * 100)
        : 0;

    return (
        <div className="space-y-3">
            <DepotFoncierCard dossier={dossier} peutGerer={peutGerer} />
            {formalites.length > 0 && (
                <Card>
                    <CardContent className="p-4 space-y-3">
                        <div className="flex items-center justify-between">
                            <span className="text-xs text-slate-500">
                                Progression globale
                            </span>
                            <span className="text-xs text-slate-500">
                                {termine} / {formalites.length} démarches
                                terminées ({progression}%)
                            </span>
                        </div>
                        <Progress value={progression} className="h-1.5" />
                        <div className="flex items-center gap-4 text-xs text-slate-500 flex-wrap">
                            <span className="flex items-center gap-1">
                                <span className="h-2 w-2 rounded-full bg-success" />{" "}
                                Reçu : {termine}
                            </span>
                            <span className="flex items-center gap-1">
                                <span className="h-2 w-2 rounded-full bg-danger" />{" "}
                                Retard : {retard}
                            </span>
                            <span className="flex items-center gap-1">
                                <span className="h-2 w-2 rounded-full bg-amber-400" />{" "}
                                À déposer : {aDeposer}
                            </span>
                            <span className="flex items-center gap-1">
                                <span className="h-2 w-2 rounded-full bg-slate-300" />{" "}
                                Bloqué : {bloque}
                            </span>
                        </div>
                        <div className="grid grid-cols-3 gap-3 pt-1">
                            <div className="rounded-lg border border-slate-100 p-2.5">
                                <div className="text-[10px] text-slate-400 uppercase tracking-wide">
                                    Frais estimés
                                </div>
                                <div className="text-sm font-semibold text-ink font-ref mt-0.5">
                                    {fraisEstimes.toLocaleString("fr-FR")} GNF
                                </div>
                            </div>
                            <div className="rounded-lg border border-slate-100 p-2.5">
                                <div className="text-[10px] text-slate-400 uppercase tracking-wide">
                                    Déjà payés
                                </div>
                                <div className="text-sm font-semibold text-success font-ref mt-0.5">
                                    {dejaPayes.toLocaleString("fr-FR")} GNF
                                </div>
                            </div>
                            <div className="rounded-lg border border-slate-100 p-2.5">
                                <div className="text-[10px] text-slate-400 uppercase tracking-wide">
                                    Reste à payer
                                </div>
                                <div className="text-sm font-semibold text-warning-text font-ref mt-0.5">
                                    {resteAPayer.toLocaleString("fr-FR")} GNF
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            )}

            {/* Liste vide */}
            {!formalites.length && (
                <Card>
                    <CardContent className="p-6 text-center py-12">
                        <Building className="h-10 w-10 text-slate-200 mx-auto mb-3" />
                        <p className="text-slate-500 text-sm font-medium">
                            Aucune formalité pour ce dossier
                        </p>
                        <p className="text-xs text-slate-400 mt-1">
                            Les formalités sont générées automatiquement depuis
                            les barèmes configurés pour ce type d'acte.
                        </p>
                    </CardContent>
                </Card>
            )}

            {/* Cartes */}
            {formalites.map((f) => (
                <FormaliteCardDossier key={f.id} f={f} peutGerer={peutGerer} />
            ))}
        </div>
    );
}

function ExpeditionTab({ dossier, reference, can }) {
    // Aperçu déplié sous la ligne concernée, et non dans le panneau de pied de page.
    const apercu = useApercuEnLigne();

    const [generatingId, setGeneratingId] = useState(null);
    const peutGerer = can?.genererCourriers;
    const modeles = dossier.courrierModelesApplicables ?? [];
    const courriers = dossier.courriers ?? [];

    const genererCourrier = (modele) => {
        setGeneratingId(modele.id);
        router.post(
            `/dossiers/${reference}/courriers/generer`,
            { modele_courrier_id: modele.id },
            {
                preserveScroll: true,
                onError: notifyValidationError,
                onFinish: () => setGeneratingId(null),
            },
        );
    };

    // Plus d'envoi en un clic (2026-11-17) : la date de transmission et la personne qui
    // transmet sont exigées — voir ModalEnvoiCourrier.
    const [aEnvoyer, setAEnvoyer] = useState(null);
    const marquerEnvoye = (courrier) => setAEnvoyer(courrier);

    // Rattache à chaque modèle applicable le dernier courrier déjà généré à
    // partir de lui (le cas échéant), pour proposer aperçu/téléchargement/envoi
    // au même endroit que le bouton « Générer » plutôt que dans une liste séparée.
    const dernierParModele = new Map();
    modeles.forEach((m) => {
        const dernier = courriers
            .filter((c) => c.type === "transmission" && c.objet === m.nom)
            .sort((a, b) => b.id - a.id)[0];
        if (dernier) dernierParModele.set(m.id, dernier);
    });
    const idsDejaAffiches = new Set(
        [...dernierParModele.values()].map((c) => c.id),
    );
    const autresCourriers = courriers.filter((c) => !idsDejaAffiches.has(c.id));

    return (
        <div className="space-y-4">
            <ModalEnvoiCourrier
                courrier={aEnvoyer}
                onClose={() => setAEnvoyer(null)}
            />
            {modeles.length > 0 && (
                <Card>
                    <CardHeader className="pb-3">
                        <CardTitle className="text-sm">
                            Lettres de transmission disponibles
                        </CardTitle>
                        <p className="text-xs text-slate-400">
                            Générées à partir des données du dossier — à relire
                            avant envoi.
                        </p>
                    </CardHeader>
                    <CardContent className="pt-0 space-y-2">
                        {modeles.map((m) => {
                            const genere = dernierParModele.get(m.id);
                            const cleApercu = `modele-${m.id}`;
                            return (
                                <div key={m.id}>
                                    <div className="flex items-center justify-between gap-3 rounded-lg border border-slate-200 p-3">
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-center gap-2 flex-wrap">
                                                <span className="text-sm font-medium text-slate-800 truncate">
                                                    {m.nom}
                                                </span>
                                                {!genere && m.modele_absent && (
                                                    <Badge variant="warning" className="text-[10px]">
                                                        Modèle à téléverser
                                                    </Badge>
                                                )}
                                                {genere && (
                                                    <Badge
                                                        variant={
                                                            genere.statut ===
                                                            "envoye"
                                                                ? "success"
                                                                : "secondary"
                                                        }
                                                        className="text-[10px]"
                                                    >
                                                        {genere.statut ===
                                                        "envoye"
                                                            ? "Envoyé"
                                                            : "Brouillon"}
                                                    </Badge>
                                                )}
                                            </div>
                                            {genere?.envoye_at && (
                                                <p className="text-xs text-slate-400 mt-0.5">
                                                    envoyé le {genere.envoye_at}
                                                    {genere.transmis_par &&
                                                        ` par ${genere.transmis_par}`}
                                                </p>
                                            )}
                                        </div>
                                        <div className="flex items-center gap-1 shrink-0">
                                            {genere?.has_file && (
                                                <>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        title={
                                                            apercu.estOuvert(
                                                                cleApercu,
                                                            )
                                                                ? "Masquer l'aperçu"
                                                                : "Aperçu"
                                                        }
                                                        onClick={() =>
                                                            apercu.basculer(
                                                                cleApercu,
                                                            )
                                                        }
                                                    >
                                                        <Eye
                                                            className={cn(
                                                                "h-3.5 w-3.5",
                                                                apercu.estOuvert(
                                                                    cleApercu,
                                                                ) &&
                                                                    "text-seal",
                                                            )}
                                                        />
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        title="Télécharger"
                                                        onClick={() =>
                                                            telechargerFichier(
                                                                genere.url_download,
                                                            )
                                                        }
                                                    >
                                                        <Download className="h-3.5 w-3.5" />
                                                    </Button>
                                                </>
                                            )}
                                            {genere &&
                                                peutGerer &&
                                                genere.statut !== "envoye" && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        title="Marquer envoyé"
                                                        onClick={() =>
                                                            marquerEnvoye(
                                                                genere,
                                                            )
                                                        }
                                                    >
                                                        <MailCheck className="h-3.5 w-3.5 text-slate-400" />
                                                    </Button>
                                                )}
                                            {/* Générer une fois seulement : « Régénérer » est retiré
                                                (retour R10, 2026-11-16), et le serveur refuse une seconde
                                                génération du même modèle. Pour refaire un courrier, on le
                                                supprime depuis l'écran Courriers. */}
                                            {peutGerer && !genere && !m.modele_absent && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-8 gap-1.5"
                                                    disabled={
                                                        generatingId === m.id
                                                    }
                                                    onClick={() =>
                                                        genererCourrier(m)
                                                    }
                                                >
                                                    <Send
                                                        className={cn(
                                                            "h-3.5 w-3.5",
                                                            generatingId ===
                                                                m.id &&
                                                                "animate-pulse",
                                                        )}
                                                    />
                                                    {generatingId === m.id
                                                        ? "Génération…"
                                                        : "Générer"}
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                    {genere?.has_file && (
                                        <ApercuSousLigne
                                            ouvert={apercu.estOuvert(cleApercu)}
                                            doc={{
                                                id: genere.id,
                                                nom: genere.objet,
                                                chemin_fichier:
                                                    genere.chemin_fichier,
                                            }}
                                            previewUrl={genere.url_preview}
                                            downloadUrl={genere.url_download}
                                            onFermer={apercu.fermer}
                                        />
                                    )}
                                </div>
                            );
                        })}
                    </CardContent>
                </Card>
            )}

            {autresCourriers.length === 0 ? (
                modeles.length === 0 && (
                    <Card>
                        <CardContent className="p-6 text-center py-12">
                            <Mail className="h-10 w-10 text-slate-200 mx-auto mb-3" />
                            <p className="text-slate-500 text-sm font-medium">
                                Aucun courrier pour ce dossier
                            </p>
                            <p className="text-xs text-slate-400 mt-1">
                                Aucun modèle de courrier n'est configuré pour ce
                                type d'acte.
                            </p>
                        </CardContent>
                    </Card>
                )
            ) : (
                <div className="space-y-2">
                    <p className="text-xs font-semibold text-slate-400 uppercase tracking-wider">
                        Autres courriers
                    </p>
                    {autresCourriers.map((c) => (
                        <Card key={c.id}>
                            <CardContent className="p-4 flex items-center justify-between gap-3">
                                <div className="min-w-0">
                                    <div className="flex items-center gap-2 flex-wrap">
                                        <span className="text-sm font-medium text-slate-800 truncate">
                                            {c.objet}
                                        </span>
                                        <Badge
                                            variant={
                                                c.statut === "envoye"
                                                    ? "success"
                                                    : "secondary"
                                            }
                                            className="text-[10px]"
                                        >
                                            {c.statut === "envoye"
                                                ? "Envoyé"
                                                : "Brouillon"}
                                        </Badge>
                                    </div>
                                    <p className="text-xs text-slate-400 mt-0.5 truncate">
                                        {c.destinataire ||
                                            "Destinataire non renseigné"}
                                        {c.envoye_at &&
                                            ` · envoyé le ${c.envoye_at}`}
                                        {c.transmis_par &&
                                            ` par ${c.transmis_par}`}
                                    </p>
                                </div>
                                <div className="flex items-center gap-1 shrink-0">
                                    {c.has_file && (
                                        <>
                                            <Button
                                                variant="ghost"
                                                size="icon-sm"
                                                title={
                                                    apercu.estOuvert(
                                                        `courrier-${c.id}`,
                                                    )
                                                        ? "Masquer l'aperçu"
                                                        : "Aperçu"
                                                }
                                                onClick={() =>
                                                    apercu.basculer(
                                                        `courrier-${c.id}`,
                                                    )
                                                }
                                            >
                                                <Eye
                                                    className={cn(
                                                        "h-3.5 w-3.5",
                                                        apercu.estOuvert(
                                                            `courrier-${c.id}`,
                                                        ) && "text-seal",
                                                    )}
                                                />
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="icon-sm"
                                                title="Télécharger"
                                                onClick={() =>
                                                    telechargerFichier(
                                                        c.url_download,
                                                    )
                                                }
                                            >
                                                <Download className="h-3.5 w-3.5" />
                                            </Button>
                                        </>
                                    )}
                                    {peutGerer && c.statut !== "envoye" && (
                                        <Button
                                            variant="ghost"
                                            size="icon-sm"
                                            title="Marquer envoyé"
                                            onClick={() => marquerEnvoye(c)}
                                        >
                                            <MailCheck className="h-3.5 w-3.5 text-slate-400" />
                                        </Button>
                                    )}
                                </div>
                            </CardContent>
                            {c.has_file && (
                                <div className="px-4 pb-3">
                                    <ApercuSousLigne
                                        ouvert={apercu.estOuvert(
                                            `courrier-${c.id}`,
                                        )}
                                        doc={{
                                            id: c.id,
                                            nom: c.objet,
                                            chemin_fichier: c.chemin_fichier,
                                        }}
                                        previewUrl={c.url_preview}
                                        downloadUrl={c.url_download}
                                        onFermer={apercu.fermer}
                                    />
                                </div>
                            )}
                        </Card>
                    ))}
                </div>
            )}
        </div>
    );
}

/**
 * Conditions restant à remplir pour quitter l'étape courante.
 *
 * ⚠️ Miroir de DossierStepService::verifierPrerequis(), qui reste l'autorité : ce
 * fichier n'affiche que ce que le serveur appliquera. Toute règle modifiée là-bas
 * doit l'être ici — contrairement aux deux `match` PHP (exhaustifs), ce `switch`
 * JavaScript n'a aucun filet si une étape est ajoutée.
 *
 * Chaque blocage est un objet { texte, tab?, ancre? } : `tab`/`ancre` rendent le
 * message cliquable pour amener directement à l'endroit où agir, plutôt que de
 * laisser l'utilisateur chercher la section concernée.
 */
/**
 * Où corriger une anomalie métier — clé d'anomalie → onglet, ancre et libellé du bouton.
 *
 * Elle vit **côté client** et non dans le payload, délibérément : les ancres sont des
 * identifiants DOM (`ANCRE_ACCORD_CLIENT`, `ANCRE_PIECES_PARTIES`) exportés par les composants.
 * Les faire émettre par le serveur créerait une quatrième duplication PHP/JS à garder par un
 * test de parité, pour un gain nul.
 *
 * ⚠️ Une clé absente de cette table n'est **pas** perdue : son message s'affiche sans bouton.
 * C'est la propriété qui compte — un blocage nouveau est toujours visible, jamais avalé.
 */
const CIBLES_BLOCANTS = {
    // Vente (module Vente, lot 5).
    prix_vente: { tab: "prix", action: "Voir le prix" },
    succession: { tab: "informations", action: "Corriger le questionnaire" },
    heritier_mineur: { tab: "informations", action: "Compléter le représentant" },
    liberation: { tab: "prix", action: "Constater la libération" },
    // Règles de société — la correction passe par le questionnaire ou la fiche société.
    soc_denomination: {
        tab: "informations",
        action: "Corriger le questionnaire",
    },
    soc_capital: { tab: "informations", action: "Corriger le questionnaire" },
    soc_associes: { tab: "informations", action: "Corriger le questionnaire" },
    soc_titres: { tab: "informations", action: "Corriger le questionnaire" },
    soc_administrateurs: { tab: "informations", action: "Corriger le questionnaire" },
    soc_commissaire: {
        tab: "informations",
        action: "Corriger le questionnaire",
    },
    soc_capacite: { tab: "informations", action: "Corriger le questionnaire" },
    modif_types: { tab: "informations", action: "Corriger le questionnaire" },
    modif_incompatibles: {
        tab: "informations",
        action: "Corriger le questionnaire",
    },
    modif_societe: { tab: "informations", action: "Rattacher la société" },
    modif_pieces_societe: {
        tab: "informations",
        action: "Verser le dossier constitutif",
    },
    modif_assemblee: {
        tab: "informations",
        action: "Corriger le questionnaire",
    },
    modif_valeur_parts: {
        tab: "informations",
        action: "Corriger le questionnaire",
    },
    modif_parties_cession: {
        tab: "informations",
        ancre: ANCRE_PIECES_PARTIES,
        action: "Compléter les parties",
    },
    modif_gerant: { tab: "informations", action: "Corriger le questionnaire" },
    modif_forme: { tab: "informations", action: "Corriger le questionnaire" },
    modif_commissaire: { tab: "informations", action: "Corriger le questionnaire" },
    modif_societe_mere: { tab: "informations", action: "Corriger le questionnaire" },
    modif_fermeture: { tab: "informations", action: "Corriger le questionnaire" },
    actes_requis: { tab: "documents", action: "Voir les actes" },
    statuts_a_reprendre: { tab: "documents", action: "Voir les actes" },
    // Dissolution-liquidation.
    dissolution_phase: { tab: "informations", action: "Choisir la phase" },
    dissolution_cycle_vie: { tab: "informations", action: "Voir le registre" },
    dissolution_assemblee: { tab: "informations", action: "Dater l'assemblée" },
    dissolution_liquidateur: {
        tab: "informations",
        action: "Nommer le liquidateur",
    },
    // Représentation d'une partie.
    representation_sans_representant: {
        tab: "informations",
        ancre: ANCRE_PIECES_PARTIES,
        action: "Compléter la représentation",
    },
    representation_sans_motif: {
        tab: "informations",
        ancre: ANCRE_PIECES_PARTIES,
        action: "Préciser le motif",
    },
    representation_titre: {
        tab: "informations",
        ancre: ANCRE_PIECES_PARTIES,
        action: "Dater la procuration",
    },
    representation_chaine: {
        tab: "informations",
        ancre: ANCRE_PIECES_PARTIES,
        action: "Corriger la représentation",
    },
};

function getStepBlockers(dossier) {
    const etape = dossier?.etape?.value;
    const docs = dossier?.documents ?? [];
    const formalites = dossier?.formalites ?? [];
    const revision = dossier?.revision;

    switch (etape) {
        // Constitution du dossier — miroir de
        // DossierStepService::erreursDeConstitution(). Partagé par les deux premières
        // étapes : l'Édition rejoue ces contrôles pour les dossiers antérieurs au
        // 2026-08-04, qui n'ont jamais franchi d'Initialisation.
        case "initialisation":
        case "edition": {
            const b = [];
            if (!dossier.objet?.trim())
                b.push({ texte: "L'objet du dossier n'est pas renseigné" });
            if (!dossier.notaire)
                b.push({ texte: "Aucun notaire n'est assigné au dossier" });
            if (!dossier.reviseur)
                b.push({
                    texte: "Aucun certificateur n'est assigné au dossier",
                });
            /*
             * Les pièces qui manquent, **nommées**.
             *
             * Deux défauts corrigés le 2026-12-02, signalés par l'étude sur une procuration :
             *
             * 1. Le panneau ne nommait que les personnes. « Pièces justificatives manquantes
             *    pour : Ibrahima DIALLO » n'apprend pas *laquelle* : il fallait ouvrir l'onglet,
             *    trouver la personne, dérouler sa checklist. Sur une pièce qui n'a jamais été
             *    demandée à la création — la procuration d'un dossier antérieur au bloc de
             *    représentation, par exemple — le clerc ne pouvait pas deviner d'où elle sortait.
             * 2. Il comptait les pièces **à confirmer**, que le serveur ignore
             *    (`Partie::pieceEstBloquante()`, miroir `aUnePieceBloquanteManquante()`). Le
             *    panneau annonçait donc un blocage là où « Avancer » serait passé — exactement
             *    l'inverse du service rendu.
             *
             * Le caractère bloquant n'est pas réécrit ici : `a_confirmer` est **servi** par la
             * checklist, on ne fait que le lire — même règle que `lib/piecesRequises.js`.
             */
            const manques = (dossier.parties ?? [])
                .map((p) => ({
                    nom: p.nom,
                    pieces: (p.piecesChecklist ?? [])
                        .filter((item) => !item.est_fourni && !item.a_confirmer)
                        .map((item) => item.label),
                }))
                .filter((p) => p.pieces.length > 0);

            if (manques.length > 0) {
                b.push({
                    texte:
                        "Pièces justificatives manquantes — " +
                        manques
                            .map((p) => `${p.nom} : ${p.pieces.join(", ")}`)
                            .join(" ; "),
                    tab: "informations",
                    ancre: ANCRE_PIECES_PARTIES,
                    action: "Compléter les pièces",
                });
            }
            // Libellé **et caractère bloquant** portés par le dossier : une modification de
            // statuts attend la décision des associés, pas une fiche de recueil signée, et une
            // dissolution ne bloque pas du tout (voir App\Support\AccordsInitialisation).
            // `!== false` plutôt que `=== true` : le repli d'une page ouverte avant le
            // déploiement n'a pas la clé, et doit rester conservateur.
            const attendu = dossier.accordAttendu;
            const accordBloque = attendu?.exigence
                ? attendu.exigence === "bloquante"
                : true;

            if (accordBloque && !dossier.accordClient?.est_signe_cachete) {
                b.push({
                    texte: attendu
                        ? `« ${attendu.nom} » n'a pas été téléversé`
                        : "L'accord signé du client sur le questionnaire n'a pas été téléversé",
                    tab: "informations",
                    ancre: ANCRE_ACCORD_CLIENT,
                    action:
                        attendu?.imprimable === false
                            ? "Déposer la décision"
                            : "Déposer l'accord",
                });
            } else if (accordBloque && dossier.accordClient?.caduc) {
                // R23 : miroir de DossierStepService — le questionnaire a changé depuis l'accord.
                b.push({
                    texte: `Le questionnaire a été modifié depuis l'accord du client (${dossier.accordClient.signe_cachete_at}) : faites-le signer de nouveau`,
                    tab: "informations",
                    ancre: ANCRE_ACCORD_CLIENT,
                    action: "Faire signer",
                });
            }
            // Les actes ne sont générés qu'à l'entrée en Édition : ne rien exiger avant.
            if (etape === "edition" && docs.length === 0) {
                b.push({
                    texte: "Aucun acte n'a été produit — au moins un est requis",
                    tab: "documents",
                    action: "Voir les actes",
                });
            }

            // ── Règles métier, calculées par le SERVEUR ──────────────────────
            // Règles de société (capital minimum, commissaire aux comptes, cohérence du cycle
            // de vie d'une dissolution…) et de représentation. Elles n'apparaissaient nulle
            // part ici : le panneau pouvait être vide alors que le serveur refusait, et le
            // clerc ne le découvrait qu'en cliquant « Avancer ».
            //
            // Elles ne sont **pas réécrites en JavaScript** — le serveur les calcule et les
            // envoie (`DossierStepService::anomaliesMetier()`). Une règle ajoutée demain
            // apparaîtra ici sans une ligne de front. C'est la sortie que le devbook §9
            // désignait pour ce troisième miroir.
            //
            // `CIBLES_BLOCANTS` n'ajoute qu'un bouton quand on sait où mener ; une clé inconnue
            // s'affiche **sans** bouton plutôt que de disparaître.
            for (const anomalie of dossier.blocantsMetier ?? []) {
                // La carte statique d'abord, l'anomalie ensuite : quand le serveur fournit sa
                // propre sortie (`lien`, `action`), elle prime sur la cible par défaut du
                // code — c'est lui qui sait que la correction se fait dans un autre dossier.
                b.push({
                    ...(CIBLES_BLOCANTS[anomalie.cle] ?? {}),
                    ...anomalie,
                });
            }

            return b;
        }
        case "revision": {
            if (revision?.statut === "valide") return [];
            const texte =
                {
                    renvoye:
                        "Certification renvoyée en correction — les points signalés doivent être corrigés",
                    en_attente:
                        "Certification en attente — elle doit être évaluée par le certificateur",
                    en_cours:
                        "Certification en cours — elle doit être validée pour continuer",
                }[revision?.statut] ??
                "La certification doit être validée avant de passer aux signatures";
            return [
                ...(dossier.blocantsMetier ?? []).map((a) => ({
                    ...(CIBLES_BLOCANTS[a.cle] ?? {}),
                    ...a,
                })),
                { texte, tab: "revision", action: "Ouvrir la certification" },
            ];
        }
        case "signature": {
            const b = [];
            const nonSignes = (dossier.signataires ?? []).filter((s) => !s.date);
            if (nonSignes.length || !dossier.date_signature_client) {
                b.push({
                    texte: nonSignes.length
                        ? `Date de signature manquante : ${nonSignes.map((s) => s.nom).join(", ")}`
                        : "La date de signature du client n'est pas renseignée",
                    tab: "signature",
                    action: "Renseigner",
                });
            }
            if (!dossier.date_signature_notaire) {
                b.push({
                    texte: "La date de signature du notaire n'est pas renseignée",
                    tab: "signature",
                    action: "Renseigner",
                });
            }
            // Calculé par le serveur : initiales manquantes, donc actes impossibles à numéroter.
            for (const anomalie of dossier.blocantsMetier ?? []) {
                b.push({ ...(CIBLES_BLOCANTS[anomalie.cle] ?? {}), ...anomalie });
            }
            return b;
        }
        case "formalites": {
            // « Terminée » = retour reçu (le statut `cloture` par formalité a été
            // supprimé) — voir StatutFormalite::estTerminee() côté serveur.
            const nonClos = formalites.filter(
                (f) => f.statut !== "retour_recu",
            );
            if (nonClos.length === 0) return [];
            const noms = nonClos
                .map((f) => f.libelle || f.organismeLabel || f.organisme)
                .join(", ");
            return [
                {
                    texte: `${nonClos.length} formalité(s) sans retour enregistré : ${noms}`,
                    tab: "formalites",
                    action: "Ouvrir les formalités",
                },
            ];
        }
        case "expedition": {
            // Règle alignée sur verifierExpedition() : la facture doit être soldée — sauf pour une
            // vente, où le serveur donne ce qui bloque et où la facture n'est qu'un rappel.
            const b = (dossier.blocantsMetier ?? []).map((a) => ({
                ...(CIBLES_BLOCANTS[a.cle] ?? {}),
                ...a,
            }));
            if (dossier.suiviPrix) return b;
            const factures = dossier?.factures ?? [];
            const resteAPayer = factures.reduce(
                (acc, f) => acc + (f.soldeRestant ?? 0),
                0,
            );
            if (resteAPayer > 0) {
                // Miroir du message serveur (verifierExpedition) : une proforma s'émet d'abord.
                const proforma = factures.some(
                    (f) => f.estProforma && (f.total_chiffres ?? 0) > 0,
                );
                b.push({
                    texte: `Facture non soldée : ${fmtGNF(resteAPayer)} GNF restent à encaisser.${proforma ? " La facture est encore une proforma : émettez-la pour pouvoir l'encaisser." : ""}`,
                    tab: "facturation",
                    action: "Aller à la facturation",
                });
            }

            return b;
        }
        // 'cloture' : étape terminale, aucun bouton « Avancer » n'est rendu.
        default:
            return [];
    }
}

const fmtGNF = (n) => Number(n || 0).toLocaleString("fr-FR");

/**
 * Date et personne qui expédie la facture (retour R11, 2026-11-16) — l'en-tête n'était modifiable
 * nulle part. L'expéditeur est un texte libre, prérempli avec l'utilisateur connecté quand la
 * facture n'en porte pas encore.
 */
function ModalEnteteFacture({ open, onClose, facture, vente = null }) {
    const { props } = usePage();
    const connecte = props.auth?.user?.name ?? "";
    // Banques de l'étude (2026-11-20) : on choisit la banque, le numéro de compte suit. Le compte
    // déjà retenu reste proposé s'il a été désactivé depuis — sinon le `<select>` afficherait
    // « Aucune » tout en gardant l'identifiant, et enregistrer le retirerait.
    const comptes = useMemo(() => {
        const actifs = props.comptesBancaires ?? [];
        if (!facture.compte_bancaire_id || actifs.some((c) => c.id === facture.compte_bancaire_id)) return actifs;
        return [...actifs, { id: facture.compte_bancaire_id, banque: facture.banque, numero: facture.compte_numero }];
    }, [props.comptesBancaires, facture.compte_bancaire_id]);
    const [date, setDate] = useState(facture.note_date_iso ?? "");
    const [expediteur, setExpediteur] = useState(facture.expediteur ?? connecte);
    const [compteId, setCompteId] = useState(facture.compte_bancaire_id ? String(facture.compte_bancaire_id) : "");
    const [pages, setPages] = useState(facture.nb_pages ?? "");
    const [enregistrement, setEnregistrement] = useState(false);
    const compteChoisi = comptes.find((c) => String(c.id) === compteId);

    useEffect(() => {
        if (open) {
            setDate(facture.note_date_iso ?? "");
            setExpediteur(facture.expediteur ?? connecte);
            setCompteId(facture.compte_bancaire_id ? String(facture.compte_bancaire_id) : "");
            setPages(facture.nb_pages ?? "");
        }
    }, [open, facture.id]);

    const enregistrer = (e) => {
        e.preventDefault();
        setEnregistrement(true);
        router.patch(
            `/factures/${facture.id}/entete`,
            {
                note_date: date,
                expediteur: expediteur || null,
                compte_bancaire_id: compteId ? Number(compteId) : null,
                // Envoyé seulement si la facture compte des pages : sinon le champ n'existe pas.
                ...(facture.comptePages ? { nb_pages: pages === "" ? null : Number(pages) } : {}),
            },
            {
                preserveScroll: true,
                onError: notifyValidationError,
                onSuccess: onClose,
                onFinish: () => setEnregistrement(false),
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-w-md">
                <DialogHeader>
                    <DialogTitle>En-tête de la facture</DialogTitle>
                </DialogHeader>
                <form onSubmit={enregistrer} className="space-y-4">
                    <div className="space-y-1.5">
                        <Label htmlFor="facture-date">Date de la facture</Label>
                        <DateField
                            id="facture-date"
                            value={isoDateToFR(date)}
                            onValueChange={(v) => setDate(frDateToISO(v))}
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="facture-expediteur">
                            Personne qui expédie
                        </Label>
                        <Input
                            id="facture-expediteur"
                            value={expediteur}
                            onChange={(e) => setExpediteur(e.target.value)}
                            maxLength={150}
                            placeholder="Nom de la personne qui expédie"
                        />
                    </div>
                    <div className="space-y-1.5">
                        <Label htmlFor="facture-banque">Banque de règlement</Label>
                        <select
                            id="facture-banque"
                            value={compteId}
                            onChange={(e) => setCompteId(e.target.value)}
                            className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-seal"
                        >
                            <option value="">Aucune</option>
                            {comptes.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.banque}
                                </option>
                            ))}
                        </select>
                        {compteChoisi && (
                            <p className="text-xs text-slate-500">
                                N° de compte imprimé :{" "}
                                <span className="font-ref text-slate-700">
                                    {compteChoisi.numero} {compteChoisi.banque}
                                </span>
                                {compteChoisi.a_verifier && (
                                    <span className="block text-amber-700 mt-1">
                                        ⚠ Numéro à vérifier : lu sur une liste manuscrite, un chiffre reste
                                        douteux. Corrigez-le dans Paramètres → Comptes bancaires.
                                    </span>
                                )}
                            </p>
                        )}
                    </div>
                    {facture.comptePages && (
                        <div className="space-y-1.5">
                            <Label htmlFor="facture-pages">Nombre de pages</Label>
                            <Input
                                id="facture-pages"
                                type="number"
                                min={0}
                                max={9999}
                                value={pages}
                                onChange={(e) => setPages(e.target.value)}
                                placeholder="ex. 11"
                            />
                            <p className="text-xs text-slate-500">
                                {vente ? "Pour une vente : pages du contrat," : "Pour une société : pages des statuts, de la DNSV et de l'acte de dépôt,"}{" "}
                                <strong>sans les pages de garde</strong>. Elles donnent la quantité des
                                timbres fiscaux et des rôles.
                            </p>
                        </div>
                    )}
                    <div className="flex justify-end gap-2 pt-4 border-t border-slate-100">
                        <Button type="button" variant="ghost" onClick={onClose} disabled={enregistrement}>
                            Annuler
                        </Button>
                        <Button type="submit" variant="seal" disabled={enregistrement || !date}>
                            {enregistrement ? "Enregistrement…" : "Enregistrer"}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * L'onglet Facturation : **toutes** les factures du dossier, la principale d'abord.
 *
 * Il n'affichait que la dernière (`dossier.factures[length - 1]`) — juste tant qu'un dossier n'en
 * portait qu'une. Depuis la facture complémentaire des droits d'enregistrement (2026-11-23), la
 * dernière est la complémentaire : la principale aurait disparu de l'écran, paiements compris.
 */
function FacturationTab({ dossier, can }) {
    const factures = dossier.factures ?? [];

    const ordonnees = [
        ...factures.filter((f) => !f.estComplementaire),
        ...factures.filter((f) => f.estComplementaire),
    ];

    return (
        <div className="space-y-10">
            {/* Comptabilité du dossier (2026-11-23) — en tête, même sans facture : l'étude peut
                verser à un organisme avant d'avoir facturé, et c'est alors une avance à voir. */}
            <div className="space-y-5">
                <SituationFinanciereCard situation={dossier.situationFinanciere} />
                <VersementsCard dossier={dossier} peutGerer={!!can?.gererFacturation} />
            </div>

            {!factures.length ? (
                <Card>
                    <CardContent className="p-6 text-center py-12">
                        <FileText className="h-10 w-10 text-slate-200 mx-auto mb-3" />
                        <p className="text-slate-500 text-sm font-medium">
                            Aucune facture générée
                        </p>
                        <p className="text-xs text-slate-400 mt-1">
                            La facture sera calculée selon les barèmes configurés.
                        </p>
                    </CardContent>
                </Card>
            ) : ordonnees.map((facture) => (
                <CarteFacture key={facture.id} dossier={dossier} can={can} facture={facture} />
            ))}
            <PlusValueIndicative donnees={dossier.factureVente?.plusValue} />
        </div>
    );
}

function CarteFacture({ dossier, can, facture }) {
    // Une vente s'imprime depuis le fichier Excel de l'étude (module Vente, lot 6).
    const vente = dossier.factureVente;
    // Aperçu du reçu déplié sous la ligne de paiement concernée.
    const apercu = useApercuEnLigne();

    const [paiementOpen, setPaiementOpen] = useState(false);
    const [paiementEnEdition, setPaiementEnEdition] = useState(null);
    const [paiementASupprimer, setPaiementASupprimer] = useState(null);
    const [ligneOpen, setLigneOpen] = useState(false);
    const [ligneEnEdition, setLigneEnEdition] = useState(null);
    const [ligneASupprimer, setLigneASupprimer] = useState(null);
    const [enteteOpen, setEnteteOpen] = useState(false);
    const [emission, setEmission] = useState(false);
    const [recalcul, setRecalcul] = useState(false);
    const peutGerer = !!can?.gererFacturation;

    const genererRecu = (p) => {
        router.post(
            `/paiements/${p.id}/recu`,
            {},
            { preserveScroll: true, onError: notifyValidationError },
        );
    };

    const paiements = facture.paiements ?? [];
    const soldeRestant = facture.soldeRestant ?? 0;
    // Les lignes ne restent modifiables que tant qu'aucun paiement n'a été
    // enregistré — au-delà, le total ne doit plus bouger sous des encaissements
    // déjà effectués (même verrou que côté backend, voir FactureController).
    const lignesModifiables = peutGerer && paiements.length === 0;

    // Monter / descendre une ligne d'un rang. On n'envoie qu'une direction : le voisin se décide
    // côté serveur, sur l'état réel de la base — une liste réordonnée depuis une page périmée
    // placerait de travers des lignes qui partent au client.
    const deplacerLigne = (ligne, direction) => {
        router.patch(
            `/lignes/${ligne.id}/deplacer`,
            { direction },
            { preserveScroll: true, onError: notifyValidationError },
        );
    };

    return (
        <div className="space-y-5">
            <ModalLigneFacture
                open={ligneOpen || !!ligneEnEdition}
                onClose={() => {
                    setLigneOpen(false);
                    setLigneEnEdition(null);
                }}
                factureId={facture.id}
                ligne={ligneEnEdition}
                assiette={vente ? facture.assiette_chiffres : null}
            />
            <ConfirmDialog
                open={!!ligneASupprimer}
                onClose={() => setLigneASupprimer(null)}
                title="Supprimer cette ligne ?"
                description={
                    ligneASupprimer
                        ? `La ligne « ${ligneASupprimer.designation} » sera définitivement supprimée.`
                        : ""
                }
                confirmLabel="Supprimer"
                onConfirm={() => {
                    router.delete(`/lignes/${ligneASupprimer.id}`, {
                        preserveScroll: true,
                        onError: notifyValidationError,
                    });
                }}
            />
            <ModalEnregistrerPaiement
                open={paiementOpen || !!paiementEnEdition}
                onClose={() => {
                    setPaiementOpen(false);
                    setPaiementEnEdition(null);
                }}
                dossierReference={dossier.reference}
                factureId={facture.id}
                soldeRestant={soldeRestant}
                totalFacture={facture.total_chiffres}
                paiement={paiementEnEdition}
            />
            <ConfirmDialog
                open={!!paiementASupprimer}
                onClose={() => setPaiementASupprimer(null)}
                title="Supprimer ce paiement ?"
                description={
                    paiementASupprimer
                        ? `Le paiement de ${fmtGNF(paiementASupprimer.montant)} GNF du ${paiementASupprimer.date_paiement} sera définitivement supprimé.`
                        : ""
                }
                confirmLabel="Supprimer"
                onConfirm={() => {
                    router.delete(`/paiements/${paiementASupprimer.id}`, {
                        preserveScroll: true,
                        onError: notifyValidationError,
                    });
                }}
            />

            {/* Tuiles de synthèse */}
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <Card>
                    <CardContent className="p-4">
                        <div className="text-[10px] text-slate-400 uppercase tracking-wide">
                            {/* « Honoraires facturés » jusqu'au 2026-11-23, alors que le chiffre est le
                                total de la facture, débours compris : faux à côté de la situation
                                financière, qui sépare les deux. */}
                            {facture.estComplementaire ? "Droits facturés" : "Total de la facture"}
                        </div>
                        <div className="text-lg font-semibold text-ink font-ref mt-0.5">
                            {fmtGNF(facture.total_chiffres)} GNF
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent className="p-4">
                        <div className="text-[10px] text-slate-400 uppercase tracking-wide">
                            Encaissé sur cette facture
                        </div>
                        <div className="text-lg font-semibold text-success font-ref mt-0.5">
                            {fmtGNF(facture.totalPaye)} GNF
                        </div>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent className="p-4">
                        <div className="text-[10px] text-slate-400 uppercase tracking-wide">
                            {soldeRestant < 0
                                ? "Trop-perçu"
                                : "Solde restant dû"}
                        </div>
                        {/* Un trop-perçu n'est plus un état atteignable (le total des paiements
                        est plafonné au total facturé) : quand il apparaît, c'est une anomalie
                        de données antérieures — donc en rouge, pas en vert. */}
                        <div
                            className={cn(
                                "text-lg font-semibold font-ref mt-0.5",
                                soldeRestant < 0
                                    ? "text-danger"
                                    : soldeRestant > 0
                                      ? "text-warning-text"
                                      : "text-success",
                            )}
                        >
                            {fmtGNF(Math.abs(soldeRestant))} GNF
                        </div>
                    </CardContent>
                </Card>
            </div>

            {facture.estTropPercue && (
                <div className="flex items-start gap-2.5 p-3 rounded-lg bg-danger-bg border border-danger/20 text-xs text-danger-text">
                    <AlertTriangle className="h-4 w-4 shrink-0 mt-0.5" />
                    <span>
                        <strong>Anomalie à corriger.</strong> Cette facture a
                        encaissé{" "}
                        <span className="font-ref">
                            {fmtGNF(Math.abs(soldeRestant))} GNF
                        </span>{" "}
                        de plus que son total. Le total des paiements ne peut
                        plus dépasser le total facturé — cet écart vient d'un
                        enregistrement antérieur à cette règle. Corrigez ou
                        supprimez un paiement ci-dessous (possible tant qu'aucun
                        reçu n'a été émis).
                    </span>
                </div>
            )}

            <ModalEnteteFacture
                open={enteteOpen}
                onClose={() => setEnteteOpen(false)}
                vente={vente}
                facture={facture}
            />

            <Card>
                <CardHeader className="pb-3 border-b border-slate-100 flex flex-row flex-wrap justify-between items-center gap-3">
                    <div>
                        <CardTitle>
                            {facture.estComplementaire
                                ? facture.estProforma
                                    ? "Facture complémentaire — proforma"
                                    : "Facture complémentaire"
                                : facture.estProforma
                                  ? "Facture proforma"
                                  : "Note de frais / Facture"}
                        </CardTitle>
                        <p className="text-xs text-slate-500 mt-1">
                            {facture.estComplementaire
                                ? `Droits liquidés au retour des Impôts${facture.origineNumero ? ` — complète la facture N° ${facture.origineNumero}` : ""}`
                                : "Générée automatiquement d'après les barèmes"}
                        </p>
                    </div>
                    {/* `flex-wrap` : avec « Émettre » et « En-tête » (2026-11-16), cinq boutons ne tiennent plus
                        sur une ligne étroite — ils débordaient hors de la carte, tronqués. */}
                    <div className="flex flex-wrap justify-end gap-2">
                        {lignesModifiables && (
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1"
                                onClick={() => setLigneOpen(true)}
                            >
                                <Plus className="h-3.5 w-3.5" /> Ajouter une
                                ligne
                            </Button>
                        )}
                        {/* Reconstruire la note depuis les barèmes (2026-12-08).
                            Offert sur une proforma seulement : une note émise porte un numéro
                            légal, la refaire trouerait le registre — le serveur le refuse de
                            toute façon et le dit, ici on ne propose simplement pas un geste
                            qui n'aboutira pas. Le refus pour paiement encaissé, lui, remonte
                            en message : il dépend de l'état, pas du type de note. */}
                        {peutGerer && facture.estProforma && (
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1"
                                disabled={recalcul}
                                title="Refaire les lignes d'après les barèmes du type d'acte. Remises, en-tête et lignes ajoutées à la main sont conservés."
                                onClick={() => {
                                    if (!window.confirm(
                                        `Recalculer la note depuis les barèmes ?

Les lignes issues des barèmes sont refaites.
Les remises, l'en-tête et les lignes ajoutées à la main sont conservés.`,
                                    )) return;

                                    setRecalcul(true);
                                    router.post(
                                        `/dossiers/${dossier.reference}/facture/recalculer`,
                                        {},
                                        {
                                            preserveScroll: true,
                                            onError: notifyValidationError,
                                            onFinish: () => setRecalcul(false),
                                        },
                                    );
                                }}
                            >
                                <RefreshCw className={cn('h-3.5 w-3.5', recalcul && 'animate-spin')} />
                                {recalcul ? 'Recalcul…' : 'Recalculer'}
                            </Button>
                        )}
                        {/* Proforma → facture émise (R20, 2026-11-16) : le numéro n'est attribué
                            qu'ici. Grisé sans montant, avec la raison au survol. */}
                        {peutGerer && facture.estProforma && (
                            <Button
                                variant="seal"
                                size="sm"
                                className="h-8 gap-1"
                                disabled={emission || !(facture.total_chiffres > 0)}
                                title={
                                    facture.total_chiffres > 0
                                        ? "Attribuer le numéro de facture et la dater d'aujourd'hui"
                                        : "Une facture sans montant ne s'émet pas : ajoutez d'abord une ligne"
                                }
                                onClick={() => {
                                    setEmission(true);
                                    router.post(
                                        `/factures/${facture.id}/emettre`,
                                        {},
                                        {
                                            preserveScroll: true,
                                            onError: notifyValidationError,
                                            onFinish: () => setEmission(false),
                                        },
                                    );
                                }}
                            >
                                <Stamp className="h-3.5 w-3.5" />
                                {emission ? "Émission…" : "Émettre la facture"}
                            </Button>
                        )}
                        {peutGerer && (
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1"
                                onClick={() => setEnteteOpen(true)}
                                title="Date, personne qui expédie, banque de règlement et nombre de pages"
                            >
                                <Pencil className="h-3.5 w-3.5" /> En-tête
                            </Button>
                        )}
                        {peutGerer && (
                            <Button
                                variant={facture.estProforma ? "outline" : "seal"}
                                size="sm"
                                className="h-8 gap-1"
                                onClick={() => setPaiementOpen(true)}
                                disabled={!facture.peutRecevoirPaiement}
                                title={
                                    facture.peutRecevoirPaiement
                                        ? undefined
                                        : facture.estProforma
                                          ? "Proforma : émettez la facture avant d'enregistrer un paiement"
                                          : facture.total_chiffres > 0
                                          ? "Facture entièrement soldée — le total des paiements ne peut pas dépasser le total facturé"
                                          : "Aucun montant à encaisser : ajoutez d'abord une ligne à la facture"
                                }
                            >
                                <Wallet className="h-3.5 w-3.5" /> Enregistrer
                                paiement
                            </Button>
                        )}
                        {/* ⚠️ Plus d'attribut `download` sur un lien nu. C'est lui qui rendait le
                            défaut silencieux : quand la réponse était une page HTML — erreur
                            serveur, redirection de session — le navigateur l'enregistrait quand même,
                            sous le nom du dernier segment d'URL, d'où le « telecharger.htm »
                            inexploitable. `telechargerFichier` vérifie le type reçu et **le dit**
                            plutôt que de déposer une page web déguisée en facture. */}
                        <Button
                            variant="outline"
                            size="sm"
                            className="h-8 gap-1"
                            onClick={() =>
                                telechargerFichier(
                                    `/factures/${facture.id}/telecharger`,
                                )
                            }
                        >
                            <Download className="h-3.5 w-3.5" /> {vente ? "PDF" : "Télécharger"}
                        </Button>
                        {vente && (
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1"
                                onClick={() => telechargerFichier(`/factures/${facture.id}/excel`)}
                            >
                                <Download className="h-3.5 w-3.5" /> Excel
                            </Button>
                        )}
                    </div>
                </CardHeader>
                <CardContent className="pt-5 space-y-6">
                    {vente?.pdfEnEchec && (
                        <p className="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                            <AlertTriangle className="h-3.5 w-3.5 shrink-0 mt-0.5" />
                            Le dernier PDF a gardé l'ancienne présentation : LibreOffice n'a pas répondu sur le serveur.
                            Le fichier Excel, lui, suit le modèle de l'étude.
                        </p>
                    )}
                    {vente && lignesModifiables && !facture.estComplementaire && (
                        <LignesFacultatives factureId={facture.id} lignes={vente.facultatives} />
                    )}
                    {/* En-tête facture */}
                    <div className="flex justify-between items-start">
                        <div>
                            <div className="font-medium text-slate-800 text-sm">
                                {facture.objet}
                            </div>
                            {!facture.estComplementaire && (
                                <div className="text-xs text-slate-500 mt-0.5">
                                    Assiette de calcul :{" "}
                                    {fmtGNF(facture.assiette_chiffres)} GNF
                                </div>
                            )}
                        </div>
                        <div className="text-right">
                            {facture.estProforma ? (
                                <div className="inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-700">
                                    Proforma
                                    <span className="font-normal text-amber-600">
                                        · numéro attribué à l'émission
                                    </span>
                                </div>
                            ) : (
                                <div className="text-sm font-semibold text-seal">
                                    N° {facture.note_numero}
                                </div>
                            )}
                            <div className="text-xs text-slate-500 mt-0.5">
                                {facture.note_date}
                            </div>
                            {facture.expediteur && (
                                <div className="text-xs text-slate-400 mt-0.5">
                                    Expédiée par {facture.expediteur}
                                </div>
                            )}
                            <div className="text-xs mt-0.5">
                                {facture.banque ? (
                                    <span className="text-slate-500">
                                        Compte : <span className="font-ref">{facture.compte_numero}</span> {facture.banque}
                                    </span>
                                ) : (
                                    <span className="text-amber-700">Aucune banque choisie — voir « En-tête »</span>
                                )}
                            </div>
                            {facture.comptePages && (
                                <div className={cn("text-xs mt-0.5", facture.nb_pages > 0 ? "text-slate-500" : "text-amber-700")}>
                                    {facture.nb_pages > 0
                                        ? `${facture.nb_pages} page(s) pour les timbres et les rôles`
                                        : facture.estProforma
                                          ? "Nombre de pages à indiquer — requis pour émettre"
                                          : "Nombre de pages non renseigné"}
                                </div>
                            )}
                            {/* Pourquoi le comptage automatique n'a rien donné (2026-12-17) : sans
                                cette ligne, « à indiquer » laissait croire à un oubli. */}
                            {facture.pagesRaison && (
                                <div className="text-xs mt-0.5 text-amber-700 max-w-md ml-auto">
                                    {facture.pagesRaison}
                                </div>
                            )}
                        </div>
                    </div>

                    {facture.estProforma && (dossier.lignesSansActe?.length ?? 0) > 0 && (
                        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            <p className="font-medium">Ces lignes portent sur un acte absent du dossier :</p>
                            <ul className="list-disc pl-4">
                                {dossier.lignesSansActe.map((l) => <li key={l}>{l}</li>)}
                            </ul>
                            <p>Déposez l'acte, ou retirez la ligne s'il n'est pas dû.</p>
                        </div>
                    )}

                    {/* Tableau des lignes */}
                    <div className="border rounded-lg overflow-hidden">
                        <table className="w-full text-sm">
                            <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 text-xs text-left">
                                <tr>
                                    <th className="px-4 py-2 font-medium">
                                        Désignation
                                    </th>
                                    <th className="px-4 py-2 font-medium text-right w-24">
                                        Qté
                                    </th>
                                    {/* ⚠️ **Renommées le 2026-12-10, pour cesser de mentir.**

                                        Cette colonne s'appelait « Montant (GNF) » et portait le
                                        prix unitaire, tandis que la colonne « MONTANT (GNF) » de
                                        la facture imprimée porte le **total** de la ligne. Sur
                                        52 timbres à 3 000, l'écran affichait 3 000 et le papier
                                        156 000 sous le même intitulé : l'étude a conclu que sa
                                        facture n'était pas à jour.

                                        Le .docx reprend le formulaire papier de l'étude et n'a
                                        qu'une colonne, le total. C'est donc l'écran qui emprunte
                                        un mot déjà pris, pas le papier qui se trompe. */}
                                    <th className="px-4 py-2 font-medium text-right w-36">
                                        P.U. (GNF)
                                    </th>
                                    <th className="px-4 py-2 font-medium text-right w-36">
                                        Montant (GNF)
                                    </th>
                                    {lignesModifiables && (
                                        <th className="px-4 py-2 font-medium text-right w-32"></th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {facture.lignes?.map((ligne, i) => (
                                    <tr
                                        key={i}
                                        className="hover:bg-slate-50 transition-colors"
                                    >
                                        <td className="px-4 py-3 text-slate-700">
                                            {ligne.designationImprimee ?? ligne.designation}
                                            {/* La remise se lit sous ses deux formes, comme elle se saisit. */}
                                            {ligne.remiseMontant > 0 && (
                                                <span className="ml-2 inline-flex items-center rounded bg-amber-50 px-1.5 py-0.5 text-[11px] font-medium text-amber-700">
                                                    remise{" "}
                                                    {fmtGNF(
                                                        ligne.remiseMontant,
                                                    )}{" "}
                                                    GNF (
                                                    {ligne.remisePourcentage} %)
                                                </span>
                                            )}
                                            {/* Un tarif revu à la baisse peut rendre une remise en montant plus
                                                grande que la ligne : elle est plafonnée au calcul, jamais corrigée
                                                en silence. */}
                                            {ligne.remiseDepasse && (
                                                <span className="ml-2 text-[11px] text-danger">
                                                    ⚠️ remise supérieure au
                                                    montant de la ligne
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-slate-500 text-right">
                                            {ligne.quantite}
                                        </td>
                                        <td className="px-4 py-3 text-slate-600 text-right font-ref">
                                            {fmtGNF(ligne.montant)}
                                        </td>
                                        <td className="px-4 py-3 text-right font-ref">
                                            {ligne.remiseMontant > 0 && (
                                                <span className="mr-1.5 text-xs text-slate-400 line-through">
                                                    {fmtGNF(ligne.montantBrut)}
                                                </span>
                                            )}
                                            <span className="font-medium text-slate-800">
                                                {fmtGNF(ligne.total)}
                                            </span>
                                        </td>
                                        {lignesModifiables && (
                                            <td className="px-4 py-3 text-right">
                                                <div className="flex items-center justify-end gap-1">
                                                    {/* L'ordre des lignes est celui de la note
                                                        remise au client. Il est porté par la
                                                        ligne : réordonner un barème ensuite ne
                                                        réécrit pas une note déjà établie. */}
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        disabled={i === 0}
                                                        className="h-7 w-7 text-slate-300 hover:text-ink disabled:opacity-30"
                                                        title="Monter cette ligne"
                                                        onClick={() =>
                                                            deplacerLigne(
                                                                ligne,
                                                                "haut",
                                                            )
                                                        }
                                                    >
                                                        <ArrowUp className="h-3.5 w-3.5" />
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        disabled={
                                                            i ===
                                                            (facture.lignes?.length ?? 0) - 1
                                                        }
                                                        className="h-7 w-7 text-slate-300 hover:text-ink disabled:opacity-30"
                                                        title="Descendre cette ligne"
                                                        onClick={() =>
                                                            deplacerLigne(
                                                                ligne,
                                                                "bas",
                                                            )
                                                        }
                                                    >
                                                        <ArrowDown className="h-3.5 w-3.5" />
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        className="h-7 w-7 text-slate-400 hover:text-seal"
                                                        title="Modifier"
                                                        onClick={() =>
                                                            setLigneEnEdition(
                                                                ligne,
                                                            )
                                                        }
                                                    >
                                                        <Pencil className="h-3.5 w-3.5" />
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        className="h-7 w-7 text-slate-300 hover:text-danger"
                                                        title="Supprimer"
                                                        onClick={() =>
                                                            setLigneASupprimer(
                                                                ligne,
                                                            )
                                                        }
                                                    >
                                                        <Trash2 className="h-3.5 w-3.5" />
                                                    </Button>
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot className="bg-slate-50 border-t border-slate-200">
                                {/* Le brut et les remises ne s'affichent que s'il y en a : une facture
                                    sans remise garde exactement l'allure qu'elle avait. */}
                                {facture.totalRemises > 0 && (
                                    <>
                                        <tr className="text-slate-500">
                                            <td
                                                colSpan={3}
                                                className="px-4 py-1.5 text-right text-xs"
                                            >
                                                Sous-total avant remise
                                            </td>
                                            <td className="px-4 py-1.5 text-right font-ref text-xs">
                                                {fmtGNF(facture.totalBrut)} GNF
                                            </td>
                                            {lignesModifiables && <td />}
                                        </tr>
                                        <tr className="text-amber-700">
                                            <td
                                                colSpan={3}
                                                className="px-4 py-1.5 text-right text-xs"
                                            >
                                                Remises accordées
                                            </td>
                                            <td className="px-4 py-1.5 text-right font-ref text-xs">
                                                − {fmtGNF(facture.totalRemises)}{" "}
                                                GNF
                                            </td>
                                            {lignesModifiables && <td />}
                                        </tr>
                                    </>
                                )}
                                <tr>
                                    <td
                                        colSpan={3}
                                        className="px-4 py-3 text-right font-semibold text-slate-700"
                                    >
                                        TOTAL À PAYER
                                    </td>
                                    <td className="px-4 py-3 text-right font-bold text-seal font-ref text-base">
                                        {fmtGNF(facture.total_chiffres)} GNF
                                    </td>
                                    {lignesModifiables && <td />}
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </CardContent>
            </Card>

            {/* Paiements */}
            <Card>
                <CardHeader className="pb-3 border-b border-slate-100">
                    <CardTitle>Paiements</CardTitle>
                </CardHeader>
                <CardContent className="pt-4">
                    {paiements.length === 0 && soldeRestant <= 0 ? (
                        <p className="text-sm text-slate-400 text-center py-4">
                            Aucun mouvement enregistré.
                        </p>
                    ) : (
                        <table className="w-full text-sm">
                            <thead className="text-slate-500 text-xs text-left border-b border-slate-100">
                                <tr>
                                    <th className="py-2 font-medium">Date</th>
                                    <th className="py-2 font-medium">Type</th>
                                    <th className="py-2 font-medium text-right">
                                        Montant
                                    </th>
                                    <th className="py-2 font-medium text-right">
                                        Statut
                                    </th>
                                    {peutGerer && (
                                        <th className="py-2 font-medium text-right w-20"></th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-50">
                                {paiements.map((p) => (
                                    <React.Fragment key={p.id}>
                                        <tr>
                                            <td className="py-2.5 text-slate-600">
                                                {p.date_paiement}
                                            </td>
                                            <td className="py-2.5 text-slate-700">
                                                Paiement
                                                {p.moyen_paiement &&
                                                    ` (${p.moyenLabel ?? p.moyen_paiement})`}
                                            </td>
                                            <td className="py-2.5 text-right font-ref text-success font-medium">
                                                +{fmtGNF(p.montant)}
                                            </td>
                                            <td className="py-2.5 text-right">
                                                {p.recu ? (
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-success-bg text-success-text border border-green-200">
                                                        Reçu émis
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-700 border border-amber-200">
                                                        Sans reçu
                                                    </span>
                                                )}
                                            </td>
                                            {peutGerer && (
                                                <td className="py-2.5 text-right">
                                                    {p.recu ? (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon-sm"
                                                            className="h-7 w-7 text-slate-400 hover:text-seal"
                                                            title={`Consulter le reçu ${p.recu.numero}`}
                                                            onClick={() =>
                                                                apercu.basculer(
                                                                    `recu-${p.recu.id}`,
                                                                )
                                                            }
                                                        >
                                                            <Eye className="h-3.5 w-3.5" />
                                                        </Button>
                                                    ) : (
                                                        <div className="flex items-center justify-end gap-1">
                                                            <Button
                                                                variant="ghost"
                                                                size="icon-sm"
                                                                className="h-7 w-7 text-slate-400 hover:text-seal"
                                                                title="Modifier"
                                                                onClick={() =>
                                                                    setPaiementEnEdition(
                                                                        p,
                                                                    )
                                                                }
                                                            >
                                                                <Pencil className="h-3.5 w-3.5" />
                                                            </Button>
                                                            <Button
                                                                variant="ghost"
                                                                size="icon-sm"
                                                                className="h-7 w-7 text-slate-400 hover:text-seal"
                                                                title="Générer le reçu"
                                                                onClick={() =>
                                                                    genererRecu(
                                                                        p,
                                                                    )
                                                                }
                                                            >
                                                                <Receipt className="h-3.5 w-3.5" />
                                                            </Button>
                                                            <Button
                                                                variant="ghost"
                                                                size="icon-sm"
                                                                className="h-7 w-7 text-slate-300 hover:text-danger"
                                                                title="Supprimer"
                                                                onClick={() =>
                                                                    setPaiementASupprimer(
                                                                        p,
                                                                    )
                                                                }
                                                            >
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </Button>
                                                        </div>
                                                    )}
                                                </td>
                                            )}
                                        </tr>
                                        {p.recu &&
                                            apercu.estOuvert(
                                                `recu-${p.recu.id}`,
                                            ) && (
                                                <tr>
                                                    <td
                                                        colSpan={
                                                            peutGerer ? 5 : 4
                                                        }
                                                        className="pb-3"
                                                    >
                                                        <ApercuSousLigne
                                                            ouvert
                                                            doc={{
                                                                id: p.recu.id,
                                                                nom: `Reçu ${p.recu.numero}`,
                                                                chemin_fichier:
                                                                    "recu.pdf",
                                                            }}
                                                            previewUrl={
                                                                p.recu
                                                                    .url_apercu
                                                            }
                                                            downloadUrl={
                                                                p.recu
                                                                    .url_telechargement
                                                            }
                                                            onFermer={
                                                                apercu.fermer
                                                            }
                                                        />
                                                    </td>
                                                </tr>
                                            )}
                                    </React.Fragment>
                                ))}
                                {soldeRestant > 0 && (
                                    <tr>
                                        <td className="py-2.5 text-slate-400">
                                            —
                                        </td>
                                        <td className="py-2.5 text-slate-700">
                                            Reste à payer
                                        </td>
                                        <td className="py-2.5 text-right font-ref text-warning-text font-medium">
                                            {fmtGNF(soldeRestant)}
                                        </td>
                                        <td className="py-2.5 text-right">
                                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-700 border border-amber-200">
                                                Attente
                                            </span>
                                        </td>
                                        {peutGerer && <td />}
                                    </tr>
                                )}
                                {soldeRestant < 0 && (
                                    <tr>
                                        <td className="py-2.5 text-slate-400">
                                            —
                                        </td>
                                        <td className="py-2.5 text-slate-700">
                                            Trop-perçu (provisions supérieures
                                            aux honoraires)
                                        </td>
                                        <td className="py-2.5 text-right font-ref text-success font-medium">
                                            {fmtGNF(Math.abs(soldeRestant))}
                                        </td>
                                        <td className="py-2.5 text-right">
                                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-success-bg text-success-text border border-green-200">
                                                Crédit client
                                            </span>
                                        </td>
                                        {peutGerer && <td />}
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}

// Reconstruit l'état local des verdicts de révision (par document) à partir des points
// déjà sauvegardés (tableau [{point_id, etat, commentaire}]) — point_id = id du document.
function buildInitialRevisionEtats(documents, points) {
    const byId = {};
    (points ?? []).forEach((p) => {
        byId[String(p.point_id)] = {
            etat: p.etat,
            commentaire: p.commentaire,
            perime: !!p.perime,
        };
    });
    const init = {};
    (documents ?? []).forEach((doc) => {
        const saved = byId[String(doc.id)];
        if (saved?.perime) {
            // Document régénéré depuis ce verdict (ex. questionnaire modifié) — on ne le
            // préremplit pas comme déjà évalué, le certificateur doit se prononcer à nouveau
            // sur la nouvelle version. L'ancien verdict/commentaire reste dispo pour contexte.
            init[String(doc.id)] = {
                etat: null,
                commentaire: "",
                ancienEtat: saved.etat,
                ancienCommentaire: saved.commentaire,
            };
        } else {
            init[String(doc.id)] = {
                etat: saved?.etat ?? null,
                commentaire: saved?.commentaire ?? "",
            };
        }
    });
    return init;
}

// Onglet à afficher par défaut pour chaque étape du workflow — sert à la fois
// à ouvrir le bon onglet à l'arrivée sur le dossier et à y basculer
// automatiquement dès que l'étape change (avancer, renvoyer en correction…).
const ETAPE_TAB = {
    // L'Initialisation se joue dans l'onglet Informations : accord client à déposer,
    // pièces des personnes à compléter, questionnaire à relire.
    initialisation: "informations",
    edition: "documents",
    revision: "revision",
    signature: "signature",
    formalites: "formalites",
    expedition: "expedition",
    cloture: "informations",
};

// Ordre du workflow (ETAPE_ORDER, importé de data/etapeMeta.js) — sert à estomper
// les onglets pas encore pertinents pour l'étape courante (ex. "Formalités" avant
// que le dossier n'atteigne cette étape) sans jamais les rendre inaccessibles :
// la traçabilité complète reste utile (audit, anticipation), seule la hiérarchie
// visuelle change.

// Étape minimale à partir de laquelle chaque onglet devient pleinement pertinent.
// Les onglets absents de cette table (informations, facturation) sont
// transversaux et ne sont jamais estompés.
// Étape à partir de laquelle un onglet devient pleinement actif — c'est-à-dire l'étape
// PENDANT laquelle on y travaille, pas celle qu'il porte dans son nom.
const TAB_STAGE = {
    documents: "edition",
    revision: "revision",
    signature: "signature",
    formalites: "formalites",
    expedition: "expedition",
    // ⚠️ `expedition`, pas `cloture` : la vérification de l'inventaire se fait PENDANT
    // l'Expédition — c'est le prérequis pour en sortir, et `DossierPolicy::cloturerDocuments`
    // ne l'autorise qu'à cette étape. Le régler sur `cloture` estompait l'onglet au moment
    // précis où il fallait y agir : on demandait de vérifier 19 pièces dans un onglet qui
    // s'affichait comme non atteint. Contradiction signalée en usage réel.
    cloture: "expedition",
};

// Un onglet déjà atteint une fois (des données concrètes y existent déjà) reste
// pleinement visible même si le dossier est repassé à une étape antérieure —
// après un renvoi en correction par exemple, l'étape recule de « révision » à
// « édition » mais la grille de révision déjà évaluée reste essentielle à
// consulter pour savoir quoi corriger ; l'estomper la rendrait invisible au
// moment précis où elle est le plus utile.
function tabPasEncoreAtteint(tabValue, etapeActuelle, dossier) {
    const stage = TAB_STAGE[tabValue];
    if (!stage) return false;
    if (ETAPE_ORDER.indexOf(stage) <= ETAPE_ORDER.indexOf(etapeActuelle))
        return false;

    const dejaDesDonnees = {
        documents: dossier.documents?.length > 0,
        revision: !!dossier.revision,
        formalites: dossier.formalites?.length > 0,
        expedition: dossier.courriers?.length > 0,
        // Atteint dès qu'une pièce a été vérifiée — sert au cas où le dossier reculerait
        // d'Expédition à Formalités : le travail déjà fait reste consultable.
        cloture: (dossier.clotureProgression?.verifiees ?? 0) > 0,
    }[tabValue];

    return !dejaDesDonnees;
}

export default function DossierShow() {
    const {
        dossier,
        can,
        reviseurs,
        formalistes,
        notaires,
        societe,
        modificationStatutaire,
        motifsNonAbouti,
    } = usePage().props;
    const [nonAboutiOpen, setNonAboutiOpen] = useState(false);
    const [rouvrirOpen, setRouvrirOpen] = useState(false);
    const [activeTab, setActiveTab] = useState(() => {
        const requested = new URLSearchParams(window.location.search).get(
            "tab",
        );
        return requested || ETAPE_TAB[dossier?.etape?.value] || "informations";
    });
    const [avancing, setAvancing] = useState(false);
    const [avancerErrors, setAvancerErrors] = useState([]);
    const [editDossierOpen, setEditDossierOpen] = useState(false);
    const [editQuestOpen, setEditQuestOpen] = useState(false);
    const [historiqueOpen, setHistoriqueOpen] = useState(false);
    // Aperçu des documents de l'onglet Certification, déplié sous la carte concernée.
    // Le panneau d'aperçu unique en pied de page a été supprimé : chaque liste déplie
    // désormais l'aperçu sous la ligne concernée (voir Components/documents/ApercuSousLigne).
    const apercuCertif = useApercuEnLigne();

    // L'onglet actif est reporté dans l'URL (?tab=…), lue par l'initialiseur ci-dessus.
    // Deux bénéfices : un remontage du composant — quelle qu'en soit la cause — retrouve
    // l'onglet consulté au lieu de sauter sur celui de l'étape courante (c'est ce qui se
    // produisait après « Tout vérifier » dans l'onglet Archivage), et un lien vers un
    // onglet précis devient partageable.
    // replaceState et non pushState : chaque changement d'onglet n'a pas à créer une
    // entrée d'historique que le bouton Retour devrait défaire une par une.
    useEffect(() => {
        const url = new URL(window.location.href);
        if (url.searchParams.get("tab") === activeTab) return;
        url.searchParams.set("tab", activeTab);
        window.history.replaceState(window.history.state, "", url);
    }, [activeTab]);

    // Révision — évaluation inline des documents (onglet "Révision")
    const [revisionEtats, setRevisionEtats] = useState(() =>
        buildInitialRevisionEtats(dossier.documents, dossier.revision?.points),
    );
    const [showRenvoyerDialog, setShowRenvoyerDialog] = useState(false);
    const [motifRenvoyer, setMotifRenvoyer] = useState("");
    const [savingRevision, setSavingRevision] = useState(false);
    const [validatingRevision, setValidatingRevision] = useState(false);
    const [renvoyantRevision, setRenvoyantRevision] = useState(false);

    const etape = dossier?.etape?.value ?? "";
    const reference = dossier?.reference ?? "";

    // Rôles gérés par le questionnaire de ce type d'acte — sert à distinguer les
    // "autres personnes" (rôle libre, ajoutées indépendamment du questionnaire)
    // des parties structurées (modifiables uniquement via "Modifier le questionnaire").
    const managedRoles = getManagedClientRoles(
        QUESTIONNAIRES[TYPE_ACTE_CODE_MAP[dossier.typeActe?.code]] ?? [],
    );

    const supprimerPersonne = (partie) => {
        router.delete(`/parties/${partie.id}`, {
            preserveScroll: true,
            onError: notifyValidationError,
        });
    };

    // Bascule automatiquement sur l'onglet correspondant dès que l'étape change
    // en cours de session (avancer, ou renvoyer en correction qui fait reculer
    // le dossier) — ignore le montage initial pour ne pas écraser un onglet
    // demandé explicitement via ?tab= ou l'étape courante (voir l'initialiseur
    // de useState ci-dessus).
    const etapePrecedenteRef = useRef(etape);
    useEffect(() => {
        if (etapePrecedenteRef.current !== etape) {
            setActiveTab(ETAPE_TAB[etape] ?? "informations");
            etapePrecedenteRef.current = etape;
        }
    }, [etape]);

    const blockers = can?.avancer ? getStepBlockers(dossier) : [];

    /**
     * Amène à l'endroit où lever un blocage : bascule sur l'onglet concerné puis fait
     * défiler jusqu'à la section. Le défilement est différé d'un tick — l'onglet
     * cible n'est monté qu'après le rendu déclenché par setActiveTab.
     */
    const allerAuBlocage = ({ tab, ancre }) => {
        if (tab) setActiveTab(tab);
        if (!ancre) return;
        setTimeout(() => {
            document
                .getElementById(ancre)
                ?.scrollIntoView({ behavior: "smooth", block: "start" });
        }, 60);
    };

    // Le bouton d'en-tête « Voir la certification / les formalités / l'expédition » a été retiré
    // (retour R12, 2026-11-16) : il doublait l'onglet ouvert d'office sur l'étape courante
    // (ETAPE_TAB) et se lisait comme une action alors qu'il ne faisait que changer d'onglet. Les
    // blocages gardent leur bouton « Corriger » (allerAuBlocage), qui mène, lui, au manque précis.

    const revisionDocList = dossier.documents ?? [];
    const revisionStatut = dossier.revision?.statut ?? "en_attente";
    // Un point périmé (document régénéré depuis un renvoi en correction) a déjà été
    // remis à null (etat) par buildInitialRevisionEtats — il compte donc naturellement
    // comme non-évalué ici, cohérent avec Revision::pointsValides() côté backend, qui
    // exige que le certificateur se prononce à nouveau sur la version régénérée.
    const revisionEvalues = Object.values(revisionEtats).filter(
        (e) => e.etat !== null,
    ).length;
    const revisionOk = Object.values(revisionEtats).filter(
        (e) => e.etat === "ok",
    ).length;
    const revisionACorriger = Object.values(revisionEtats).filter(
        (e) => e.etat === "a_corriger",
    ).length;
    const revisionACorrigerSansCommentaire = Object.values(revisionEtats).some(
        (e) => e.etat === "a_corriger" && !e.commentaire?.trim(),
    );
    const revisionPct =
        revisionDocList.length > 0
            ? Math.round((revisionEvalues / revisionDocList.length) * 100)
            : 0;
    const revisionCanValidate =
        revisionACorriger === 0 &&
        revisionEvalues === revisionDocList.length &&
        revisionDocList.length > 0;
    const revisionTousEvalues = revisionEvalues === revisionDocList.length;
    const revisionCanRenvoyer =
        revisionACorriger > 0 &&
        !revisionACorrigerSansCommentaire &&
        revisionTousEvalues;

    const setRevisionVerdict = (docId, etat) => {
        setRevisionEtats((prev) => ({
            ...prev,
            [docId]: { ...prev[docId], etat },
        }));
    };
    const setRevisionCommentaire = (docId, commentaire) => {
        setRevisionEtats((prev) => ({
            ...prev,
            [docId]: { ...prev[docId], commentaire },
        }));
    };

    const handleSaveRevision = () => {
        setSavingRevision(true);
        router.put(
            `/dossiers/${reference}/revision`,
            { points: revisionEtats },
            {
                preserveScroll: true,
                preserveState: true,
                onError: notifyValidationError,
                onFinish: () => setSavingRevision(false),
            },
        );
    };

    // Sauvegarde d'abord les points en base (l'évaluation ne vit qu'en état local
    // React tant qu'on n'a pas cliqué « Sauvegarder ») avant de valider/renvoyer,
    // sinon le serveur peut refuser l'action car il ne connaît pas encore les
    // verdicts que l'utilisateur vient de saisir.
    const handleValiderRevision = () => {
        setValidatingRevision(true);
        router.put(
            `/dossiers/${reference}/revision`,
            { points: revisionEtats },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    router.post(
                        `/dossiers/${reference}/revision/valider`,
                        {},
                        {
                            preserveScroll: true,
                            preserveState: true,
                            onError: notifyValidationError,
                            onFinish: () => setValidatingRevision(false),
                        },
                    );
                },
                onError: (errors) => {
                    notifyValidationError(errors);
                    setValidatingRevision(false);
                },
            },
        );
    };

    const handleRenvoyerRevision = () => {
        setRenvoyantRevision(true);
        router.put(
            `/dossiers/${reference}/revision`,
            { points: revisionEtats },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    router.post(
                        `/dossiers/${reference}/revision/renvoyer`,
                        { motif: motifRenvoyer },
                        {
                            preserveScroll: true,
                            preserveState: true,
                            onError: notifyValidationError,
                            onFinish: () => {
                                setRenvoyantRevision(false);
                                setShowRenvoyerDialog(false);
                            },
                        },
                    );
                },
                onError: (errors) => {
                    notifyValidationError(errors);
                    setRenvoyantRevision(false);
                },
            },
        );
    };

    const handleAvancer = (onDone) => {
        setAvancerErrors([]);
        setAvancing(true);
        router.post(
            `/dossiers/${reference}/avancer`,
            {},
            {
                onFinish: () => setAvancing(false),
                onError: (errors) =>
                    setAvancerErrors(Object.values(errors).flat()),
                onSuccess: () => {
                    setAvancerErrors([]);
                    onDone?.();
                },
            },
        );
    };

    if (!dossier) {
        return (
            <AppLayout
                breadcrumbs={[
                    { label: "Dossiers", href: "/dossiers" },
                    { label: "Chargement…" },
                ]}
            >
                <div className="p-6 text-center text-slate-400">
                    Chargement…
                </div>
            </AppLayout>
        );
    }

    return (
        <AppLayout
            breadcrumbs={[
                { label: "Dossiers", href: "/dossiers" },
                { label: reference },
            ]}
        >
            <Head title={`${reference} — Ayelema`} />

            <div className="flex gap-0 h-full">
                {/* Zone principale */}
                <div className="flex-1 min-w-0 overflow-y-auto">
                    {/* Barre d'action « Avancer » — toujours visible en scrollant, pour
                        qu'elle reste facile à trouver quel que soit l'onglet ou la
                        largeur d'écran (le panneau latéral droit est masqué sous xl). */}
                    {can?.avancer && (
                        <div className="sticky top-0 z-30 bg-white/95 backdrop-blur-sm border-b border-slate-200 px-6 py-3 flex items-center justify-between gap-3 shadow-sm">
                            {/* Le statut était un petit badge pâle, difficile à repérer alors
                                que c'est l'information qui commande tout le reste de l'écran :
                                pastille de couleur, libellé lisible, et position dans le
                                workflow (« 4 / 6 ») pour savoir d'un coup d'œil où en est le
                                dossier. */}
                            <div className="flex min-w-0 items-center gap-3">
                                <span
                                    className={cn(
                                        "inline-flex shrink-0 items-center gap-2 rounded-lg border px-3 py-1.5 text-sm font-semibold",
                                        ETAPE_META[dossier.etape?.value]
                                            ?.badge ??
                                            "bg-slate-100 text-slate-600 border-slate-200",
                                    )}
                                >
                                    <span
                                        className={cn(
                                            "h-2 w-2 rounded-full",
                                            ETAPE_META[dossier.etape?.value]
                                                ?.dot ?? "bg-slate-400",
                                        )}
                                    />
                                    {dossier.etape?.label}
                                    <span className="text-[11px] font-normal opacity-70">
                                        {ETAPE_ORDER.indexOf(
                                            dossier.etape?.value,
                                        ) + 1 || "?"}{" "}
                                        / {ETAPE_ORDER.length}
                                    </span>
                                </span>
                                {(avancerErrors.length > 0 ||
                                    blockers.length > 0) && (
                                    <span className="flex shrink-0 items-center gap-1 text-xs text-amber-600">
                                        <AlertTriangle className="h-3 w-3" />
                                        {
                                            (avancerErrors.length > 0
                                                ? avancerErrors
                                                : blockers
                                            ).length
                                        }{" "}
                                        condition(s) requise(s)
                                    </span>
                                )}
                            </div>
                            {/* Le bouton n'affichait que le nom de l'étape cible, précédé d'une
                                icône flèche ET suivi d'un « → » en texte : « → Expédition → ».
                                Rien n'indiquait qu'il s'agissait de faire avancer le dossier, et
                                la double flèche brouillait la lecture. Désormais une étiquette
                                « Étape suivante » surmonte la destination : l'action et la cible
                                sont lisibles séparément. */}
                            <Button
                                variant="seal"
                                size="lg"
                                className="h-auto shrink-0 gap-2.5 py-2"
                                onClick={() => handleAvancer()}
                                disabled={avancing || blockers.length > 0}
                                title={
                                    blockers.length > 0
                                        ? "Des conditions sont requises avant de passer à l'étape suivante"
                                        : dossier.etapeSuivante
                                          ? `Faire passer le dossier à l'étape ${dossier.etapeSuivante.label}`
                                          : ""
                                }
                            >
                                {avancing ? (
                                    <>
                                        <RefreshCw className="h-4 w-4 animate-spin" />
                                        Passage en cours…
                                    </>
                                ) : (
                                    <>
                                        <span className="flex flex-col items-start leading-tight text-left">
                                            {/* « Passer à » (retour R14, 2026-11-16) : l'étiquette
                                                dit l'action, et non plus seulement la position dans
                                                le workflow — « Étape suivante » se lisait comme un
                                                titre, pas comme un bouton. */}
                                            <span className="text-[10px] font-normal uppercase tracking-wide opacity-80">
                                                {dossier.etapeSuivante
                                                    ?.value === "cloture"
                                                    ? "Passer à la dernière étape"
                                                    : "Passer à"}
                                            </span>
                                            <span className="text-sm font-semibold">
                                                {dossier.etapeSuivante?.label ??
                                                    "Avancer"}
                                            </span>
                                        </span>
                                        <ArrowRight className="h-4 w-4 shrink-0" />
                                    </>
                                )}
                            </Button>
                        </div>
                    )}
                    <div className="p-6 space-y-5 max-w-[960px]">
                        {/* En-tête dossier */}
                        <motion.div
                            initial={{ opacity: 0, y: 6 }}
                            animate={{ opacity: 1, y: 0 }}
                        >
                            <Card>
                                <CardContent className="p-5">
                                    <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                                        <div className="space-y-2">
                                            <div className="flex items-center gap-2 flex-wrap">
                                                <span className="font-ref text-sm text-seal">
                                                    {reference}
                                                </span>
                                                {/* Statut également ici : l'en-tête collant n'apparaît
                                                    que si l'utilisateur peut faire avancer le dossier
                                                    (voir la condition plus haut), or tout le monde doit
                                                    savoir où il en est. */}
                                                <span
                                                    className={cn(
                                                        "inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold",
                                                        ETAPE_META[
                                                            dossier.etape?.value
                                                        ]?.badge ??
                                                            "bg-slate-100 text-slate-600 border-slate-200",
                                                    )}
                                                >
                                                    <span
                                                        className={cn(
                                                            "h-1.5 w-1.5 rounded-full",
                                                            ETAPE_META[
                                                                dossier.etape
                                                                    ?.value
                                                            ]?.dot ??
                                                                "bg-slate-400",
                                                        )}
                                                    />
                                                    {dossier.etape?.label}
                                                </span>
                                                {dossier.nonAbouti && (
                                                    <Badge
                                                        variant="danger"
                                                        className="gap-1"
                                                    >
                                                        <Ban className="h-2.5 w-2.5" />
                                                        Non abouti
                                                    </Badge>
                                                )}
                                                {dossier.typeActe
                                                    ?.categorie && (
                                                    <Badge variant="secondary">
                                                        {
                                                            dossier.typeActe
                                                                .categorie
                                                        }
                                                    </Badge>
                                                )}
                                                {dossier.typeActe?.label && (
                                                    <Badge variant="outline">
                                                        {dossier.typeActe.label}
                                                    </Badge>
                                                )}
                                                {dossier.estEnRetard && (
                                                    <Badge
                                                        variant="danger"
                                                        className="gap-1"
                                                    >
                                                        <AlertTriangle className="h-2.5 w-2.5" />
                                                        En retard
                                                    </Badge>
                                                )}
                                                {dossier.est_test && (
                                                    <Badge variant="secondary">
                                                        Test
                                                    </Badge>
                                                )}
                                                {dossier.urgent && (
                                                    <Badge
                                                        variant="warning"
                                                        className="gap-1"
                                                    >
                                                        <Zap className="h-2.5 w-2.5" />
                                                        Urgent
                                                    </Badge>
                                                )}
                                            </div>
                                            <h1 className="font-serif text-display text-ink">
                                                {dossier.objet}
                                            </h1>
                                            <div className="flex items-center gap-4 text-xs text-slate-500">
                                                {dossier.echeance && (
                                                    <span
                                                        className={cn(
                                                            "flex items-center gap-1",
                                                            dossier.estEnRetard &&
                                                                "text-danger",
                                                        )}
                                                    >
                                                        <Clock className="h-3 w-3" />
                                                        Échéance{" "}
                                                        {dossier.echeance}
                                                    </span>
                                                )}
                                                {dossier.assiette > 0 && (
                                                    <span
                                                        className="font-ref"
                                                        title="Assiette déduite du questionnaire (capital, prix, loyers) — celle de la note de frais"
                                                    >
                                                        {fmtGNF(
                                                            dossier.assiette,
                                                        )}{" "}
                                                        GNF
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-2 shrink-0 flex-wrap">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                className="h-8 gap-1.5"
                                                onClick={() =>
                                                    setHistoriqueOpen(true)
                                                }
                                                title="Historique du dossier"
                                            >
                                                <History className="h-3.5 w-3.5" />
                                                Historique
                                            </Button>
                                            {can?.update && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    className="h-8 gap-1.5"
                                                    onClick={() =>
                                                        setEditDossierOpen(true)
                                                    }
                                                    title={
                                                        can?.modifierObjet
                                                            ? "Modifier le dossier"
                                                            : "Échéance, urgence, notes et assignations — l'objet est figé depuis la certification"
                                                    }
                                                >
                                                    <Pencil className="h-3.5 w-3.5" />
                                                    {can?.modifierObjet
                                                        ? "Modifier"
                                                        : "Suivi"}
                                                </Button>
                                            )}
                                            {can?.declarerNonAbouti && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    className="h-8 gap-1.5 text-slate-500 hover:text-danger"
                                                    onClick={() =>
                                                        setNonAboutiOpen(true)
                                                    }
                                                >
                                                    <Ban className="h-3.5 w-3.5" />
                                                    Non abouti
                                                </Button>
                                            )}
                                        </div>
                                    </div>

                                    {dossier.nonAbouti && (
                                        <div className="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-200 bg-danger-bg p-3">
                                            <div className="min-w-0 text-xs text-danger-text">
                                                <p className="font-semibold">
                                                    Dossier non abouti —{" "}
                                                    {dossier.nonAbouti.motif}
                                                </p>
                                                {dossier.nonAbouti
                                                    .precision && (
                                                    <p className="mt-0.5 whitespace-pre-line break-words">
                                                        {
                                                            dossier.nonAbouti
                                                                .precision
                                                        }
                                                    </p>
                                                )}
                                                <p className="mt-0.5 opacity-80">
                                                    Arrêté à l'étape{" "}
                                                    {dossier.etape?.label} le{" "}
                                                    {dossier.nonAbouti.le}
                                                    {dossier.nonAbouti.par &&
                                                        ` par ${dossier.nonAbouti.par}`}
                                                    .
                                                </p>
                                            </div>
                                            {can?.rouvrir && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    className="h-8 shrink-0"
                                                    onClick={() =>
                                                        setRouvrirOpen(true)
                                                    }
                                                >
                                                    Rouvrir le dossier
                                                </Button>
                                            )}
                                        </div>
                                    )}

                                    {/* Les actes sortent en quittant l'Initialisation : c'est ici que la liste sert. */}
                                    {can?.avancer &&
                                        dossier.etape?.value === "initialisation" && (
                                            <ChampsManquantsVente
                                                dossier={dossier}
                                                reference={reference}
                                                onCompleter={
                                                    can?.modifierQuestionnaire
                                                        ? () => setEditQuestOpen(true)
                                                        : null
                                                }
                                                className="mt-3"
                                            />
                                        )}

                                    {/* Conditions requises avant avancer */}
                                    {can?.avancer &&
                                        (avancerErrors.length > 0 ||
                                            blockers.length > 0) && (
                                            <div className="mt-3 p-3 rounded-lg border bg-amber-50 border-amber-200">
                                                <div className="flex items-start gap-2">
                                                    <AlertTriangle className="h-4 w-4 text-amber-500 mt-0.5 shrink-0" />
                                                    <div className="flex-1">
                                                        <p className="text-xs font-semibold text-amber-800 mb-1.5">
                                                            Conditions requises
                                                            avant de passer à
                                                            l'étape suivante
                                                        </p>
                                                        <ul className="space-y-1">
                                                            {/* Les erreurs serveur arrivent en chaînes brutes, les blocages
                                                            calculés en objets { texte, tab?, ancre? } — normalisés ici
                                                            pour n'avoir qu'un seul rendu. */}
                                                            {(avancerErrors.length >
                                                            0
                                                                ? avancerErrors.map(
                                                                      (
                                                                          texte,
                                                                      ) => ({
                                                                          texte,
                                                                      }),
                                                                  )
                                                                : blockers
                                                            ).map((item, i) => (
                                                                <li
                                                                    key={i}
                                                                    className="text-xs text-amber-700 flex items-start gap-1.5"
                                                                >
                                                                    <span className="mt-1.5 h-1 w-1 rounded-full bg-amber-400 shrink-0" />
                                                                    {/* Bouton explicite et non simple soulignement : le
                                                                    lien passait inaperçu, et l'utilisateur ne voyait pas
                                                                    par où lever le blocage — signalé en usage réel. */}
                                                                    {item.lien ||
                                                                    item.tab ? (
                                                                        <span className="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                                                            <span>
                                                                                {
                                                                                    item.texte
                                                                                }
                                                                            </span>
                                                                            {/* `lien` prime sur `tab` : quand la correction se fait
                                                                            dans un **autre** dossier, aucun onglet d'ici n'y mène.
                                                                            Le blocage d'une clôture de liquidation renvoie ainsi
                                                                            vers le dossier de dissolution qui n'a pas encore été
                                                                            expédié — il nommait l'action « Voir le registre »,
                                                                            qui invitait à corriger le statut à la main. */}
                                                                            {item.lien ? (
                                                                                <Link
                                                                                    href={
                                                                                        item.lien
                                                                                    }
                                                                                    className="inline-flex shrink-0 items-center gap-1 rounded-md border border-amber-300 bg-white/70 px-2 py-0.5 text-[11px] font-medium text-amber-800 transition-colors hover:bg-white"
                                                                                >
                                                                                    {item.action ??
                                                                                        "Ouvrir"}
                                                                                    <ArrowRight className="h-3 w-3" />
                                                                                </Link>
                                                                            ) : (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() =>
                                                                                        allerAuBlocage(
                                                                                            item,
                                                                                        )
                                                                                    }
                                                                                    className="inline-flex shrink-0 items-center gap-1 rounded-md border border-amber-300 bg-white/70 px-2 py-0.5 text-[11px] font-medium text-amber-800 transition-colors hover:bg-white"
                                                                                >
                                                                                    {item.action ??
                                                                                        "Corriger"}
                                                                                    <ArrowRight className="h-3 w-3" />
                                                                                </button>
                                                                            )}
                                                                        </span>
                                                                    ) : (
                                                                        item.texte
                                                                    )}
                                                                </li>
                                                            ))}
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div>
                                        )}

                                    {/* Rappel : dossier renvoyé en correction */}
                                    {etape === "edition" &&
                                        dossier.revision?.statut ===
                                            "renvoye" && (
                                            <div className="mt-3 p-3 rounded-lg border bg-danger-bg border-red-200">
                                                <div className="flex items-start gap-2">
                                                    <AlertTriangle className="h-4 w-4 text-danger mt-0.5 shrink-0" />
                                                    <div className="flex-1">
                                                        <p className="text-xs font-semibold text-danger-text mb-1">
                                                            Ce dossier a été
                                                            renvoyé en
                                                            correction
                                                        </p>
                                                        {dossier.revision
                                                            ?.commentaire && (
                                                            <p className="text-xs text-danger-text/90 mb-1.5">
                                                                {
                                                                    dossier
                                                                        .revision
                                                                        .commentaire
                                                                }
                                                            </p>
                                                        )}
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setActiveTab(
                                                                    "revision",
                                                                )
                                                            }
                                                            className="text-xs font-medium text-danger-text underline underline-offset-2 hover:no-underline"
                                                        >
                                                            Voir le détail des
                                                            points signalés
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        )}

                                    {/* Équipe */}
                                    <div className="flex items-center gap-4 mt-4 pt-4 border-t border-slate-100 flex-wrap">
                                        {dossier.redacteur && (
                                            <div className="flex items-center gap-2">
                                                <Avatar className="h-6 w-6">
                                                    <AvatarFallback className="text-[9px] bg-ink text-white">
                                                        {dossier.redacteur
                                                            .initiales ??
                                                            dossier.redacteur.name?.slice(
                                                                0,
                                                                2,
                                                            )}
                                                    </AvatarFallback>
                                                </Avatar>
                                                <div>
                                                    <div className="text-xs font-medium text-slate-700">
                                                        {dossier.redacteur.name}
                                                    </div>
                                                    <div className="text-[10px] text-slate-400">
                                                        Rédacteur
                                                    </div>
                                                </div>
                                            </div>
                                        )}
                                        {dossier.reviseur && (
                                            <>
                                                <Separator
                                                    orientation="vertical"
                                                    className="h-6"
                                                />
                                                <div className="flex items-center gap-2">
                                                    <Avatar className="h-6 w-6">
                                                        <AvatarFallback className="text-[9px] bg-seal text-white">
                                                            {dossier.reviseur
                                                                .initiales ??
                                                                dossier.reviseur.name?.slice(
                                                                    0,
                                                                    2,
                                                                )}
                                                        </AvatarFallback>
                                                    </Avatar>
                                                    <div>
                                                        <div className="text-xs font-medium text-slate-700">
                                                            {
                                                                dossier.reviseur
                                                                    .name
                                                            }
                                                        </div>
                                                        <div className="text-[10px] text-slate-400">
                                                            Certificateur
                                                        </div>
                                                    </div>
                                                </div>
                                            </>
                                        )}
                                        {dossier.notaire && (
                                            <>
                                                <Separator
                                                    orientation="vertical"
                                                    className="h-6"
                                                />
                                                <div className="flex items-center gap-2">
                                                    <Avatar className="h-6 w-6">
                                                        <AvatarFallback className="text-[9px] bg-stone-600 text-white">
                                                            {dossier.notaire
                                                                .initiales ??
                                                                dossier.notaire.name?.slice(
                                                                    0,
                                                                    2,
                                                                )}
                                                        </AvatarFallback>
                                                    </Avatar>
                                                    <div>
                                                        <div className="text-xs font-medium text-slate-700">
                                                            {
                                                                dossier.notaire
                                                                    .name
                                                            }
                                                        </div>
                                                        <div className="text-[10px] text-slate-400">
                                                            Notaire
                                                        </div>
                                                    </div>
                                                </div>
                                            </>
                                        )}
                                    </div>
                                </CardContent>
                            </Card>
                        </motion.div>

                        <AlertesVente alertes={dossier.alertesVente} />
                        <HeritiersMineurs
                            reference={dossier.reference}
                            suivi={dossier.heritiersMineurs}
                        />

                        {/* Onglets */}
                        <motion.div
                            initial={{ opacity: 0, y: 6 }}
                            animate={{ opacity: 1, y: 0 }}
                            transition={{ delay: 0.1 }}
                        >
                            <Tabs
                                value={activeTab}
                                onValueChange={setActiveTab}
                            >
                                <TabsList className="w-full justify-start overflow-x-auto">
                                    <TabsTrigger value="informations">
                                        <span className="flex items-center gap-1.5">
                                            <Info className="h-3.5 w-3.5" />
                                            Informations
                                            {/* L'Initialisation se joue dans cet onglet : même
                                                pastille « étape en cours » que les autres. */}
                                            {etape === "initialisation" &&
                                                activeTab !==
                                                    "informations" && (
                                                    <span
                                                        className="h-1.5 w-1.5 rounded-full bg-seal"
                                                        title="Étape en cours"
                                                    />
                                                )}
                                        </span>
                                    </TabsTrigger>
                                    <TabsTrigger
                                        value="documents"
                                        className={cn(
                                            tabPasEncoreAtteint(
                                                "documents",
                                                etape,
                                                dossier,
                                            ) && "opacity-40",
                                        )}
                                    >
                                        <span className="flex items-center gap-1.5">
                                            <FileText className="h-3.5 w-3.5" />
                                            Actes & documents
                                            {dossier.documents?.length > 0 && (
                                                <span className="text-[10px] bg-slate-200 text-slate-600 px-1.5 py-0.5 rounded-full">
                                                    {dossier.documents.length}
                                                </span>
                                            )}
                                            {etape === "edition" &&
                                                activeTab !== "documents" && (
                                                    <span
                                                        className="h-1.5 w-1.5 rounded-full bg-seal"
                                                        title="Étape en cours"
                                                    />
                                                )}
                                        </span>
                                    </TabsTrigger>
                                    <TabsTrigger
                                        value="revision"
                                        className={cn(
                                            tabPasEncoreAtteint(
                                                "revision",
                                                etape,
                                                dossier,
                                            ) && "opacity-40",
                                        )}
                                    >
                                        <span className="flex items-center gap-1.5">
                                            <ClipboardCheck className="h-3.5 w-3.5" />
                                            Certification
                                            {dossier.revision?.statut ===
                                                "en_cours" && (
                                                <span className="h-1.5 w-1.5 rounded-full bg-warning" />
                                            )}
                                            {etape === "revision" &&
                                                activeTab !== "revision" && (
                                                    <span
                                                        className="h-1.5 w-1.5 rounded-full bg-seal"
                                                        title="Étape en cours"
                                                    />
                                                )}
                                        </span>
                                    </TabsTrigger>
                                    <TabsTrigger
                                        value="signature"
                                        className={cn(
                                            tabPasEncoreAtteint(
                                                "signature",
                                                etape,
                                                dossier,
                                            ) && "opacity-40",
                                        )}
                                    >
                                        <span className="flex items-center gap-1.5">
                                            <FileSignature className="h-3.5 w-3.5" />
                                            Signature
                                            {etape === "signature" &&
                                                activeTab !== "signature" && (
                                                    <span
                                                        className="h-1.5 w-1.5 rounded-full bg-seal"
                                                        title="Étape en cours"
                                                    />
                                                )}
                                        </span>
                                    </TabsTrigger>
                                    <TabsTrigger
                                        value="formalites"
                                        className={cn(
                                            tabPasEncoreAtteint(
                                                "formalites",
                                                etape,
                                                dossier,
                                            ) && "opacity-40",
                                        )}
                                    >
                                        <span className="flex items-center gap-1.5">
                                            <Building className="h-3.5 w-3.5" />
                                            Formalités
                                            {dossier.formalites?.length > 0 && (
                                                <span className="text-[10px] bg-slate-200 text-slate-600 px-1.5 py-0.5 rounded-full">
                                                    {dossier.formalites.length}
                                                </span>
                                            )}
                                            {etape === "formalites" &&
                                                activeTab !== "formalites" && (
                                                    <span
                                                        className="h-1.5 w-1.5 rounded-full bg-seal"
                                                        title="Étape en cours"
                                                    />
                                                )}
                                        </span>
                                    </TabsTrigger>
                                    <TabsTrigger
                                        value="expedition"
                                        className={cn(
                                            tabPasEncoreAtteint(
                                                "expedition",
                                                etape,
                                                dossier,
                                            ) && "opacity-40",
                                        )}
                                    >
                                        <span className="flex items-center gap-1.5">
                                            <Mail className="h-3.5 w-3.5" />
                                            Expédition
                                            {dossier.courriers?.length > 0 && (
                                                <span className="text-[10px] bg-slate-200 text-slate-600 px-1.5 py-0.5 rounded-full">
                                                    {dossier.courriers.length}
                                                </span>
                                            )}
                                            {etape === "expedition" &&
                                                activeTab !== "expedition" && (
                                                    <span
                                                        className="h-1.5 w-1.5 rounded-full bg-seal"
                                                        title="Étape en cours"
                                                    />
                                                )}
                                        </span>
                                    </TabsTrigger>
                                    {dossier.suiviPrix && (
                                        <TabsTrigger value="prix">
                                            <span className="flex items-center gap-1.5">
                                                <Banknote className="h-3.5 w-3.5" />
                                                Prix de vente
                                            </span>
                                        </TabsTrigger>
                                    )}
                                    <TabsTrigger value="facturation">
                                        <span className="flex items-center gap-1.5">
                                            <Receipt className="h-3.5 w-3.5" />
                                            Facturation
                                            {dossier.factures?.length > 0 && (
                                                <span className="text-[10px] bg-slate-200 text-slate-600 px-1.5 py-0.5 rounded-full">
                                                    {dossier.factures.length}
                                                </span>
                                            )}
                                        </span>
                                    </TabsTrigger>
                                    <TabsTrigger
                                        value="cloture"
                                        className={cn(
                                            tabPasEncoreAtteint(
                                                "cloture",
                                                etape,
                                                dossier,
                                            ) && "opacity-40",
                                        )}
                                    >
                                        <span className="flex items-center gap-1.5">
                                            <Lock className="h-3.5 w-3.5" />
                                            Archivage
                                            {(() => {
                                                // Pièces restant à vérifier dans l'inventaire. Le compteur
                                                // lisait `est_requis`, colonne vidée lors du passage à
                                                // l'inventaire dérivé : il affichait donc toujours 0.
                                                const {
                                                    total = 0,
                                                    verifiees = 0,
                                                } =
                                                    dossier.clotureProgression ??
                                                    {};
                                                const restantes =
                                                    total - verifiees;
                                                return restantes > 0 ? (
                                                    <span className="text-[10px] bg-warning-bg text-warning-text px-1.5 py-0.5 rounded-full">
                                                        {restantes}
                                                    </span>
                                                ) : total > 0 ? (
                                                    <span className="text-[10px] bg-success-bg text-success-text px-1.5 py-0.5 rounded-full">
                                                        ✓
                                                    </span>
                                                ) : null;
                                            })()}
                                            {etape === "cloture" &&
                                                activeTab !== "cloture" && (
                                                    <span
                                                        className="h-1.5 w-1.5 rounded-full bg-seal"
                                                        title="Étape en cours"
                                                    />
                                                )}
                                        </span>
                                    </TabsTrigger>
                                </TabsList>

                                {/* Onglet Informations */}
                                <TabsContent value="informations">
                                    {/* Bloc questionnaire */}
                                    <InformationsTab
                                        dossier={dossier}
                                        can={can}
                                        onEditQuest={() =>
                                            setEditQuestOpen(true)
                                        }
                                        managedRoles={managedRoles}
                                        onSupprimerPersonne={supprimerPersonne}
                                        societe={societe}
                                        modificationStatutaire={
                                            modificationStatutaire
                                        }
                                    />
                                </TabsContent>

                                {/* Onglet Actes & Documents */}
                                <TabsContent value="documents">
                                    <DocumentsTab
                                        dossier={dossier}
                                        reference={reference}
                                        etape={etape}
                                        can={can}
                                        avancing={avancing}
                                        onSubmitRevision={() => handleAvancer()}
                                        onEditQuest={() =>
                                            setEditQuestOpen(true)
                                        }
                                        onDepotFoncier={
                                            can?.gererFormalites &&
                                            ETAPE_ORDER.indexOf(etape) >= ETAPE_ORDER.indexOf("formalites")
                                                ? () => allerAuBlocage({ tab: "formalites", ancre: "depot-foncier" })
                                                : null
                                        }
                                    />
                                </TabsContent>

                                {/* Onglet Révision */}
                                <TabsContent
                                    value="revision"
                                    className="space-y-4"
                                >
                                    {/* Dialog renvoyer en correction */}
                                    {showRenvoyerDialog && (
                                        <motion.div
                                            initial={{ opacity: 0 }}
                                            animate={{ opacity: 1 }}
                                            className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
                                            onClick={(e) =>
                                                e.target === e.currentTarget &&
                                                setShowRenvoyerDialog(false)
                                            }
                                        >
                                            <motion.div
                                                initial={{
                                                    scale: 0.95,
                                                    opacity: 0,
                                                }}
                                                animate={{
                                                    scale: 1,
                                                    opacity: 1,
                                                }}
                                                className="bg-white rounded-xl shadow-dialog p-6 w-full max-w-md"
                                            >
                                                <h3 className="font-serif text-heading text-ink mb-1">
                                                    Renvoyer en correction
                                                </h3>
                                                <p className="text-sm text-slate-500 mb-4">
                                                    Décrivez le motif général du
                                                    renvoi (optionnel) — le
                                                    rédacteur le recevra en plus
                                                    des commentaires par
                                                    document.
                                                </p>
                                                <textarea
                                                    rows={3}
                                                    value={motifRenvoyer}
                                                    onChange={(e) =>
                                                        setMotifRenvoyer(
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Motif général du renvoi en correction…"
                                                    className="w-full text-sm rounded-lg border border-slate-200 px-3 py-2.5 focus:outline-none focus:ring-2 focus:ring-seal resize-none mb-4"
                                                />
                                                <div className="flex items-center gap-2 justify-end">
                                                    <Button
                                                        variant="outline"
                                                        onClick={() =>
                                                            setShowRenvoyerDialog(
                                                                false,
                                                            )
                                                        }
                                                    >
                                                        Annuler
                                                    </Button>
                                                    <Button
                                                        variant="warning"
                                                        onClick={
                                                            handleRenvoyerRevision
                                                        }
                                                        disabled={
                                                            renvoyantRevision
                                                        }
                                                    >
                                                        <AlertTriangle className="h-4 w-4" />
                                                        {renvoyantRevision
                                                            ? "Envoi…"
                                                            : "Confirmer le renvoi"}
                                                    </Button>
                                                </div>
                                            </motion.div>
                                        </motion.div>
                                    )}

                                    {/* En-tête révision */}
                                    <Card
                                        className={cn(
                                            "border-l-4",
                                            revisionStatut === "valide" &&
                                                "border-l-success",
                                            revisionStatut === "en_cours" &&
                                                "border-l-seal",
                                            revisionStatut === "renvoye" &&
                                                "border-l-danger",
                                            revisionStatut === "en_attente" &&
                                                "border-l-slate-300",
                                        )}
                                    >
                                        <CardContent className="p-5">
                                            <div className="flex items-center justify-between gap-4">
                                                <div>
                                                    <h3 className="font-serif text-heading text-ink">
                                                        Certification des actes
                                                    </h3>
                                                    {dossier.revision
                                                        ?.reviseur && (
                                                        <p className="text-sm text-slate-500 mt-0.5">
                                                            {revisionStatut ===
                                                            "valide"
                                                                ? "Certifié par"
                                                                : "Certificateur :"}{" "}
                                                            {
                                                                dossier.revision
                                                                    .reviseur
                                                                    .name
                                                            }
                                                            {revisionStatut ===
                                                                "valide" &&
                                                                dossier.revision
                                                                    .valide_at &&
                                                                ` le ${dossier.revision.valide_at}`}
                                                        </p>
                                                    )}
                                                </div>
                                                <span
                                                    className={cn(
                                                        "inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold border shrink-0",
                                                        revisionStatutColors[
                                                            revisionStatut
                                                        ] ??
                                                            "bg-slate-50 text-slate-600 border-slate-200",
                                                    )}
                                                >
                                                    {revisionStatutLabels[
                                                        revisionStatut
                                                    ] ?? revisionStatut}
                                                </span>
                                            </div>

                                            {dossier.revision?.commentaire && (
                                                <div className="p-3 rounded-lg bg-slate-50 border border-slate-200 text-sm text-slate-700 mt-4">
                                                    {
                                                        dossier.revision
                                                            .commentaire
                                                    }
                                                </div>
                                            )}

                                            {revisionDocList.length > 0 && (
                                                <div className="mt-5 space-y-2">
                                                    <div className="flex items-center justify-between text-xs">
                                                        <span className="text-slate-500">
                                                            {revisionEvalues}/
                                                            {
                                                                revisionDocList.length
                                                            }{" "}
                                                            document
                                                            {revisionDocList.length >
                                                            1
                                                                ? "s"
                                                                : ""}{" "}
                                                            évalué
                                                            {revisionEvalues > 1
                                                                ? "s"
                                                                : ""}
                                                        </span>
                                                        <div className="flex items-center gap-3">
                                                            {revisionOk > 0 && (
                                                                <span className="flex items-center gap-1 text-success">
                                                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                                                    {revisionOk}{" "}
                                                                    OK
                                                                </span>
                                                            )}
                                                            {revisionACorriger >
                                                                0 && (
                                                                <span className="flex items-center gap-1 text-danger">
                                                                    <XCircle className="h-3.5 w-3.5" />
                                                                    {
                                                                        revisionACorriger
                                                                    }{" "}
                                                                    à corriger
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                    <Progress
                                                        value={revisionPct}
                                                        indicatorClassName={
                                                            revisionACorriger >
                                                            0
                                                                ? "bg-danger"
                                                                : revisionEvalues ===
                                                                    revisionDocList.length
                                                                  ? "bg-success"
                                                                  : "bg-seal"
                                                        }
                                                    />
                                                </div>
                                            )}
                                        </CardContent>
                                    </Card>

                                    {/* Aucun document */}
                                    {revisionDocList.length === 0 && (
                                        <Card>
                                            <CardContent className="p-10 flex flex-col items-center gap-3 text-center">
                                                <FileText className="h-10 w-10 text-slate-200" />
                                                <p className="text-slate-500 text-sm">
                                                    Aucun document n'a encore
                                                    été ajouté à ce dossier.
                                                </p>
                                            </CardContent>
                                        </Card>
                                    )}

                                    {/* Liste des documents */}
                                    <div className="space-y-3">
                                        {revisionDocList.map((doc) => {
                                            const docId = String(doc.id);
                                            const etatDoc = revisionEtats[
                                                docId
                                            ] ?? {
                                                etat: null,
                                                commentaire: "",
                                            };
                                            const isOk = etatDoc.etat === "ok";
                                            const isNok =
                                                etatDoc.etat === "a_corriger";
                                            // Document régénéré depuis un renvoi en correction, pas encore réévalué dans
                                            // cette nouvelle version — l'ancien verdict est gardé pour contexte uniquement.
                                            const isCorrigeEnAttente =
                                                !etatDoc.etat &&
                                                etatDoc.ancienEtat != null;

                                            return (
                                                <Card
                                                    key={doc.id}
                                                    className={cn(
                                                        "transition-colors border",
                                                        isOk &&
                                                            "border-success/40 bg-success-bg/20",
                                                        isNok &&
                                                            "border-danger/30 bg-danger-bg/30",
                                                        isCorrigeEnAttente &&
                                                            "border-slate-200 bg-slate-50",
                                                        !isOk &&
                                                            !isNok &&
                                                            !isCorrigeEnAttente &&
                                                            "border-slate-200",
                                                    )}
                                                >
                                                    <CardContent className="p-5">
                                                        <div className="flex items-start justify-between gap-3">
                                                            <div className="flex items-start gap-3 min-w-0">
                                                                <div
                                                                    className={cn(
                                                                        "h-9 w-9 rounded-lg flex items-center justify-center shrink-0 mt-0.5",
                                                                        isOk
                                                                            ? "bg-success/10"
                                                                            : isNok
                                                                              ? "bg-danger/10"
                                                                              : isCorrigeEnAttente
                                                                                ? "bg-slate-200"
                                                                                : "bg-slate-100",
                                                                    )}
                                                                >
                                                                    {isOk ? (
                                                                        <CheckCircle2 className="h-4.5 w-4.5 text-success" />
                                                                    ) : isNok ? (
                                                                        <XCircle className="h-4.5 w-4.5 text-danger" />
                                                                    ) : isCorrigeEnAttente ? (
                                                                        <Clock className="h-4.5 w-4.5 text-slate-400" />
                                                                    ) : (
                                                                        <FileText className="h-4.5 w-4.5 text-slate-400" />
                                                                    )}
                                                                </div>
                                                                <div className="min-w-0">
                                                                    <p className="font-medium text-slate-800 leading-snug">
                                                                        {
                                                                            doc.nom
                                                                        }
                                                                    </p>
                                                                    <Badge
                                                                        variant="outline"
                                                                        className="mt-1"
                                                                    >
                                                                        {doc.typeDocLabel ??
                                                                            doc.categorie}
                                                                    </Badge>
                                                                </div>
                                                            </div>

                                                            {doc.has_file && (
                                                                <div className="flex items-center gap-1.5 shrink-0">
                                                                    <a
                                                                        href={
                                                                            doc.url_download
                                                                        }
                                                                        target="_blank"
                                                                        rel="noopener noreferrer"
                                                                        className="flex items-center gap-1 px-2.5 py-1.5 rounded-md text-xs font-medium border border-slate-200 text-slate-600 hover:border-slate-300 hover:bg-slate-50 transition-all"
                                                                    >
                                                                        <Download className="h-3.5 w-3.5" />
                                                                        Télécharger
                                                                    </a>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            apercuCertif.basculer(
                                                                                `certif-${doc.id}`,
                                                                            )
                                                                        }
                                                                        className="flex items-center gap-1 px-2.5 py-1.5 rounded-md text-xs font-medium border border-slate-200 text-slate-600 hover:border-slate-300 hover:bg-slate-50 transition-all"
                                                                    >
                                                                        <Eye className="h-3.5 w-3.5" />
                                                                        Aperçu
                                                                    </button>
                                                                </div>
                                                            )}
                                                        </div>

                                                        {doc.has_file && (
                                                            <ApercuSousLigne
                                                                ouvert={apercuCertif.estOuvert(
                                                                    `certif-${doc.id}`,
                                                                )}
                                                                doc={doc}
                                                                previewUrl={
                                                                    doc.url_preview
                                                                }
                                                                downloadUrl={
                                                                    doc.url_download
                                                                }
                                                                onFermer={
                                                                    apercuCertif.fermer
                                                                }
                                                            />
                                                        )}

                                                        {isCorrigeEnAttente && (
                                                            <div className="mt-4 pt-4 border-t border-slate-100 flex items-start gap-2 text-xs text-slate-500 bg-slate-50 rounded-lg p-3">
                                                                <Clock className="h-3.5 w-3.5 shrink-0 mt-0.5" />
                                                                <div>
                                                                    <span className="font-medium text-slate-600">
                                                                        {/* « Modifié » et non plus « Régénéré » : une
                                                                            correction déposée ou une restauration périme
                                                                            aussi le point (2026-11-16). */}
                                                                        Modifié
                                                                        depuis
                                                                        un
                                                                        renvoi
                                                                        en
                                                                        correction
                                                                    </span>
                                                                    {etatDoc.ancienCommentaire && (
                                                                        <>
                                                                            {" "}
                                                                            —
                                                                            ancien
                                                                            commentaire
                                                                            : «{" "}
                                                                            {
                                                                                etatDoc.ancienCommentaire
                                                                            }{" "}
                                                                            »
                                                                        </>
                                                                    )}
                                                                    {can?.reviser &&
                                                                        " — merci de réexaminer la nouvelle version."}
                                                                </div>
                                                            </div>
                                                        )}

                                                        {can?.reviser && (
                                                            <div className="flex items-center gap-2 mt-4 pt-4 border-t border-slate-100">
                                                                <span className="text-xs text-slate-400 mr-1">
                                                                    Verdict :
                                                                </span>
                                                                <button
                                                                    onClick={() =>
                                                                        setRevisionVerdict(
                                                                            docId,
                                                                            isOk
                                                                                ? null
                                                                                : "ok",
                                                                        )
                                                                    }
                                                                    className={cn(
                                                                        "flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-sm font-medium border transition-all",
                                                                        isOk
                                                                            ? "bg-success text-white border-success shadow-sm"
                                                                            : "bg-white text-slate-500 border-slate-200 hover:border-success hover:text-success",
                                                                    )}
                                                                >
                                                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                                                    OK
                                                                </button>
                                                                <button
                                                                    onClick={() =>
                                                                        setRevisionVerdict(
                                                                            docId,
                                                                            isNok
                                                                                ? null
                                                                                : "a_corriger",
                                                                        )
                                                                    }
                                                                    className={cn(
                                                                        "flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-sm font-medium border transition-all",
                                                                        isNok
                                                                            ? "bg-danger text-white border-danger shadow-sm"
                                                                            : "bg-white text-slate-500 border-slate-200 hover:border-danger hover:text-danger",
                                                                    )}
                                                                >
                                                                    <AlertTriangle className="h-3.5 w-3.5" />
                                                                    À corriger
                                                                </button>
                                                            </div>
                                                        )}

                                                        {(can?.reviser ||
                                                            etatDoc.commentaire) && (
                                                            <div className="mt-3">
                                                                <span className="text-xs text-slate-400">
                                                                    {isNok ? (
                                                                        <>
                                                                            Commentaire{" "}
                                                                            <span className="text-danger">
                                                                                *
                                                                            </span>{" "}
                                                                            —
                                                                            obligatoire
                                                                            pour
                                                                            un
                                                                            document
                                                                            à
                                                                            corriger
                                                                        </>
                                                                    ) : (
                                                                        "Commentaire (optionnel)"
                                                                    )}
                                                                </span>
                                                                <textarea
                                                                    value={
                                                                        etatDoc.commentaire
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) =>
                                                                        setRevisionCommentaire(
                                                                            docId,
                                                                            e
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                    placeholder="Décrivez les corrections à apporter…"
                                                                    rows={2}
                                                                    readOnly={
                                                                        !can?.reviser
                                                                    }
                                                                    className={cn(
                                                                        "mt-1 w-full text-sm rounded-lg border px-3 py-2 text-slate-700 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-seal resize-none",
                                                                        isNok &&
                                                                            !etatDoc.commentaire?.trim()
                                                                            ? "border-danger"
                                                                            : "border-slate-200",
                                                                    )}
                                                                />
                                                            </div>
                                                        )}

                                                        {!can?.reviser &&
                                                            etatDoc.etat &&
                                                            !isCorrigeEnAttente && (
                                                                <div
                                                                    className={cn(
                                                                        "mt-4 pt-4 border-t border-slate-100 flex items-center gap-2 text-sm font-medium",
                                                                        isOk
                                                                            ? "text-success"
                                                                            : "text-danger-text",
                                                                    )}
                                                                >
                                                                    {isOk ? (
                                                                        <CheckCircle2 className="h-4 w-4" />
                                                                    ) : (
                                                                        <XCircle className="h-4 w-4" />
                                                                    )}
                                                                    {isOk
                                                                        ? "Document validé"
                                                                        : "À corriger"}
                                                                </div>
                                                            )}
                                                    </CardContent>
                                                </Card>
                                            );
                                        })}
                                    </div>

                                    {/* Avertissement si documents à corriger */}
                                    {revisionACorriger > 0 && (
                                        <div className="flex items-start gap-3 p-4 rounded-lg bg-danger-bg border border-red-200 text-danger-text text-sm">
                                            <XCircle className="h-4 w-4 shrink-0 mt-0.5" />
                                            <div>
                                                {revisionStatut ===
                                                "renvoye" ? (
                                                    <>
                                                        <span className="font-medium">
                                                            Déjà renvoyé en
                                                            correction —{" "}
                                                        </span>
                                                        {revisionACorriger}{" "}
                                                        document
                                                        {revisionACorriger > 1
                                                            ? "s"
                                                            : ""}{" "}
                                                        en attente de correction
                                                        par le rédacteur.
                                                    </>
                                                ) : (
                                                    <>
                                                        <span className="font-medium">
                                                            Validation bloquée
                                                            —{" "}
                                                        </span>
                                                        {revisionACorriger}{" "}
                                                        document
                                                        {revisionACorriger > 1
                                                            ? "s"
                                                            : ""}{" "}
                                                        à corriger.
                                                        {!revisionTousEvalues &&
                                                            " Évaluez également les documents restants avant de renvoyer en correction."}
                                                        {revisionTousEvalues &&
                                                            " Renvoyez le dossier en édition pour que le rédacteur effectue les corrections."}
                                                    </>
                                                )}
                                            </div>
                                        </div>
                                    )}

                                    {/* Actions */}
                                    {can?.reviser && (
                                        <div className="flex flex-col sm:flex-row items-center gap-3 pt-1">
                                            <div className="flex-1" />
                                            <Button
                                                variant="outline"
                                                onClick={handleSaveRevision}
                                                disabled={
                                                    savingRevision ||
                                                    revisionACorrigerSansCommentaire
                                                }
                                                title={
                                                    revisionACorrigerSansCommentaire
                                                        ? "Ajoutez un commentaire aux documents « À corriger »"
                                                        : ""
                                                }
                                            >
                                                <Send className="h-4 w-4" />
                                                {savingRevision
                                                    ? "Sauvegarde…"
                                                    : "Sauvegarder"}
                                            </Button>
                                            <Button
                                                variant="warning"
                                                disabled={!revisionCanRenvoyer}
                                                onClick={() =>
                                                    setShowRenvoyerDialog(true)
                                                }
                                                title={
                                                    !revisionTousEvalues
                                                        ? "Évaluez tous les documents avant de renvoyer en correction"
                                                        : revisionACorrigerSansCommentaire
                                                          ? "Ajoutez un commentaire aux documents « À corriger »"
                                                          : ""
                                                }
                                            >
                                                <AlertTriangle className="h-4 w-4" />
                                                Renvoyer en correction
                                                {revisionACorriger > 0 && (
                                                    <span className="ml-1 text-xs bg-warning-text/20 px-1.5 py-0.5 rounded-full">
                                                        {revisionACorriger}
                                                    </span>
                                                )}
                                            </Button>
                                            <Button
                                                variant="seal"
                                                disabled={
                                                    !revisionCanValidate ||
                                                    validatingRevision ||
                                                    revisionStatut === "valide"
                                                }
                                                onClick={handleValiderRevision}
                                            >
                                                <Shield className="h-4 w-4" />
                                                {validatingRevision
                                                    ? "Validation…"
                                                    : revisionStatut ===
                                                        "valide"
                                                      ? "Certification validée ✓"
                                                      : "Valider la certification"}
                                                {!revisionCanValidate &&
                                                    revisionEvalues <
                                                        revisionDocList.length &&
                                                    revisionStatut !==
                                                        "valide" && (
                                                        <span className="text-xs opacity-70 ml-1">
                                                            (
                                                            {revisionDocList.length -
                                                                revisionEvalues}{" "}
                                                            restant
                                                            {revisionDocList.length -
                                                                revisionEvalues >
                                                            1
                                                                ? "s"
                                                                : ""}
                                                            )
                                                        </span>
                                                    )}
                                            </Button>
                                        </div>
                                    )}
                                </TabsContent>

                                {/* Onglet Signature */}
                                <TabsContent value="signature">
                                    <SignatureTab dossier={dossier} can={can} />
                                </TabsContent>

                                {/* Onglet Formalités */}
                                <TabsContent value="formalites">
                                    <FormalitesTab
                                        dossier={dossier}
                                        reference={reference}
                                        etape={etape}
                                        can={can}
                                    />
                                </TabsContent>

                                {/* Onglet Expédition */}
                                <TabsContent value="expedition">
                                    <ExpeditionTab
                                        dossier={dossier}
                                        reference={reference}
                                        can={can}
                                    />
                                </TabsContent>

                                {/* Onglet Archivage (valeur technique `cloture`, conservée pour les liens ?tab=cloture) */}
                                <TabsContent value="cloture">
                                    {/* Pas de onPreview : l'onglet Archivage déplie l'aperçu
                                        sous la pièce concernée plutôt que dans le panneau
                                        de pied de page, qui faisait perdre de vue quelle
                                        pièce on regardait sur un long inventaire. */}
                                    <ClotureTab dossier={dossier} can={can} />
                                </TabsContent>

                                {/* Onglet Prix de vente (ventes seulement) */}
                                {dossier.suiviPrix && (
                                    <TabsContent value="prix">
                                        <PrixVenteTab dossier={dossier} can={can} />
                                    </TabsContent>
                                )}

                                {/* Onglet Facturation */}
                                <TabsContent value="facturation">
                                    <FacturationTab
                                        dossier={dossier}
                                        can={can}
                                    />
                                </TabsContent>
                            </Tabs>
                        </motion.div>
                    </div>
                </div>

                {/* Panneau latéral droit */}
                <div className="hidden xl:flex w-64 shrink-0 flex-col gap-4 p-4 border-l border-slate-200 overflow-y-auto">
                    <div>
                        <h3 className="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-3">
                            Étape courante
                        </h3>
                        <div
                            className={cn(
                                "p-3 rounded-lg border",
                                ETAPE_META[dossier.etape?.value]?.badge ??
                                    "bg-slate-100 text-slate-600 border-slate-200",
                            )}
                        >
                            <div className="text-sm font-semibold">
                                {dossier.etape?.label}
                            </div>
                            {dossier.reviseur && etape === "revision" && (
                                <div className="text-xs text-slate-500 mt-1">
                                    Certificateur : {dossier.reviseur.name}
                                </div>
                            )}
                        </div>
                    </div>
                    {dossier.echeance && (
                        <>
                            <Separator />
                            <div>
                                <h3 className="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-2">
                                    Échéance
                                </h3>
                                <div
                                    className={cn(
                                        "flex items-center gap-2 text-sm",
                                        dossier.estEnRetard
                                            ? "text-danger"
                                            : "text-slate-600",
                                    )}
                                >
                                    <Clock className="h-3.5 w-3.5" />
                                    {dossier.echeance}
                                    {dossier.estEnRetard && (
                                        <span className="text-xs font-medium">
                                            (dépassée)
                                        </span>
                                    )}
                                </div>
                            </div>
                        </>
                    )}
                    {dossier.formalites?.filter((f) => f.estUrgente).length >
                        0 && (
                        <>
                            <Separator />
                            <div>
                                <h3 className="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-2">
                                    Formalités urgentes
                                </h3>
                                {dossier.formalites
                                    .filter((f) => f.estUrgente)
                                    .map((f) => (
                                        <div
                                            key={f.id}
                                            className="flex items-start gap-2 p-2 rounded-lg bg-danger-bg border border-red-200 text-danger-text text-xs mb-2"
                                        >
                                            <AlertTriangle className="h-3.5 w-3.5 shrink-0 mt-0.5" />
                                            <span>
                                                {f.libelle || f.organismeLabel}
                                            </span>
                                        </div>
                                    ))}
                            </div>
                        </>
                    )}
                    {dossier.notes && (
                        <>
                            <Separator />
                            <div>
                                <h3 className="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-2">
                                    Notes
                                </h3>
                                <p className="text-sm text-slate-600 whitespace-pre-wrap">
                                    {dossier.notes}
                                </p>
                            </div>
                        </>
                    )}
                    <Separator />
                    <button
                        onClick={() => setHistoriqueOpen(true)}
                        className="flex items-center gap-1.5 text-xs text-slate-500 hover:text-seal transition-colors"
                    >
                        <History className="h-3.5 w-3.5" />
                        Voir l'historique complet
                    </button>
                </div>
            </div>
            <ModalNonAbouti
                open={nonAboutiOpen}
                onClose={() => setNonAboutiOpen(false)}
                dossier={dossier}
                motifs={motifsNonAbouti}
            />
            <ConfirmDialog
                open={rouvrirOpen}
                onClose={() => setRouvrirOpen(false)}
                variant="seal"
                title="Rouvrir ce dossier ?"
                description={`Il reprendra à l'étape ${dossier.etape?.label} et reviendra dans les dossiers en cours.`}
                confirmLabel="Rouvrir"
                onConfirm={() =>
                    router.delete(`/dossiers/${reference}/non-abouti`, {
                        preserveScroll: true,
                        onError: notifyValidationError,
                    })
                }
            />
            {/* Modals d'édition */}
            {can?.update && (
                <>
                    <ModalEditDossier
                        open={editDossierOpen}
                        onClose={() => setEditDossierOpen(false)}
                        dossier={dossier}
                        reviseurs={reviseurs}
                        formalistes={formalistes}
                        notaires={notaires}
                        canReassigner={can?.reassigner}
                        canModifierObjet={can?.modifierObjet}
                    />
                    <ModalEditQuestionnaire
                        open={editQuestOpen}
                        onClose={() => setEditQuestOpen(false)}
                        dossier={dossier}
                        societe={societe}
                    />
                </>
            )}

            {/* Historique — regroupe l'ancien onglet "Journal", accessible depuis
                l'en-tête et le panneau latéral plutôt que noyé dans la barre
                d'onglets (qui débordait sur les écrans étroits). */}
            <Dialog open={historiqueOpen} onOpenChange={setHistoriqueOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <History className="h-4 w-4 text-seal" />
                            Historique du dossier
                        </DialogTitle>
                    </DialogHeader>
                    <div className="max-h-[60vh] overflow-y-auto -mx-6 px-6">
                        {!dossier.journal?.length ? (
                            <div className="py-8 text-center text-sm text-slate-400">
                                Aucune activité enregistrée
                            </div>
                        ) : (
                            dossier.journal.map((entry, i) => (
                                <div
                                    key={i}
                                    className="flex gap-4 py-3 border-b border-slate-50 last:border-0"
                                >
                                    <div className="shrink-0">
                                        {entry.user ? (
                                            <div className="h-5 w-5 rounded-full bg-ink text-white flex items-center justify-center text-[8px] font-semibold">
                                                {entry.user.initiales ?? "?"}
                                            </div>
                                        ) : (
                                            <div className="h-5 w-5 rounded-full bg-slate-100" />
                                        )}
                                    </div>
                                    <div className="flex-1 min-w-0">
                                        <span className="text-slate-800 text-sm">
                                            {entry.action}
                                        </span>
                                        <div className="text-xs text-slate-400 mt-0.5">
                                            {entry.created_at}
                                        </div>
                                    </div>
                                </div>
                            ))
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
