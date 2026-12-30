import { useState } from 'react';
import { AlertCircle, Plus, Trash2 } from 'lucide-react';
import { motion, AnimatePresence } from 'framer-motion';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { DateField } from '@/Components/ui/date-field';
import { NumberField } from '@/Components/ui/number-field';
import { PhoneField } from '@/Components/ui/phone-field';
import { ClientRoleSection } from '@/Components/ui/client-role-section';
import { ModalNouveauClient } from '@/Components/ModalNouveauClient';
import { mapClientToRepeatableItem, estChampIdentite, identiteMasquee, personneDuChamp, representantLibreDeLigne } from '@/lib/clientFields';
import { manquantsPourFiche, interditsPourRepresentant, natureAttendue, amorceDeFiche } from '@/lib/partiesPayload';
import { normaliserHeure } from '@/lib/heures';
import { completerLigne } from '@/lib/articlesVente';
import { representeParUnHeritier } from '@/lib/successionVente';
import { getVisibleFields, libelleRepresentant, MOTIF_REPRESENTATION_PAR_LIBELLE } from '@/data/questionnaires';
import { PieceGedRow } from '@/Components/Formalites/PieceGedRow';
import { PieceStagedRow } from '@/Components/ui/PieceStagedRow';
import { piecesRequisesPour, piecesDuRepresentant } from '@/lib/piecesRequises';

/**
 * RepeatableGroup — bloc de formulaire répétable pour associés, gérants, administrateurs, etc.
 *
 * Props :
 *   fieldDef     — définition du champ repeatable depuis questionnaires.js (fieldDef.clientRole
 *                  active le sélecteur de client par item)
 *   value        — tableau des items actuels (ex. [{nom:'...', parts_chiffres:'100'}, ...])
 *   onChange     — callback(newArray) appelé à chaque modification
 *   typeActe, donnees — le type d'acte et les réponses, dont dépendent certaines pièces d'une ligne
 *   readOnly     — si true, affiche sans contrôles d'édition
 *   partiesById  — map id → Partie (avec piecesChecklist), pour afficher la checklist de
 *                  pièces requises sous l'item déjà rattaché à une Partie réelle (item.partie_id
 *                  — voir attachPartieIds() dans Show.jsx). Absent/vide pour Create.jsx, où
 *                  aucune Partie n'existe encore avant la création du dossier.
 *   stagedPiecesRepr / onStagedPieceReprChange / piecesBrouillonRepr / onRetirerPieceBrouillonRepr
 *                — pièces du **représentant** de chaque ligne, groupe `{bloc}#repr` (2026-11-16).
 *   onLigneRetiree(idx) — la ligne idx disparaît : l'écran décale les clés de ses pièces
 *                (voir lib/piecesStagees.js — sans ça, elles passaient à la ligne suivante).
 *   reprisePour(personne, catégorie) — pièce déjà fournie ailleurs et reprise d'office à la
 *                création (R08) ; absent hors de l'assistant de création.
 *   onPersonneChangee(idx, cible) — une autre fiche est rattachée à la ligne (cible `partie`)
 *                ou à son représentant : les pièces déjà choisies étaient celles de l'autre.
 */
/**
 * D'où vient cette ligne, et a-t-elle bougé depuis ?
 *
 * Muette sur une ligne saisie à la main : il n'y a rien à comparer.
 */
function MentionRegistre({ item }) {
    const origine = item?.__registre;

    if (!origine) return null;

    const actuelles = String(item.parts_chiffres ?? '');
    const reprises  = origine.nb_parts === null || origine.nb_parts === undefined ? '' : String(origine.nb_parts);

    if (actuelles === reprises) {
        return (
            <span className="rounded-full border border-slate-200 bg-slate-50 px-1.5 py-px text-[10px] font-normal text-slate-500">
                depuis le registre
            </span>
        );
    }

    return (
        <span className="rounded-full border border-amber-200 bg-amber-50 px-1.5 py-px text-[10px] font-normal text-amber-700">
            modifié — {reprises === '' ? 'absent' : reprises} au registre
        </span>
    );
}

/**
 * Ne garde d'un apport extérieur que les clés que ce bloc déclare, et qui sont libres.
 *
 * Même prudence que pour l'identité : on complète une ligne vide, on n'écrase une valeur déjà
 * posée que si l'on **remplace** la personne — sinon changer de titulaire laisserait les parts
 * du précédent.
 */
function filtrerAuxChamps(valeurs, fieldIds, item, remplacement) {
    if (!valeurs) return {};

    const declares = new Set(fieldIds);
    const retenu = {};

    for (const [cle, valeur] of Object.entries(valeurs)) {
        if (!declares.has(cle)) continue;

        const dejaPose = item?.[cle] !== undefined && item?.[cle] !== '';
        if (dejaPose && !remplacement) continue;

        retenu[cle] = valeur;
    }

    return retenu;
}

export function RepeatableGroup({ fieldDef, value = [], onChange, readOnly = false, motifs = null, personnesDuDossier = [], onClientCreated, partiesById = {}, piecesRequises = {}, stagedPieces = {}, onStagedPieceChange, piecesBrouillon = {}, onRetirerPieceBrouillon, stagedPiecesRepr = {}, onStagedPieceReprChange, piecesBrouillonRepr = {}, onRetirerPieceBrouillonRepr, onLigneRetiree, onPersonneChangee, reprisePour, optionsDynamiques = {}, valeursRegistre = null, typeActe, donnees }) {
    const { fields = [], min = 1, max = 10, label, clientRole } = fieldDef;

    /**
     * Les choix d'un champ : son tableau `options` figé, ou une liste `optionsDe` fournie par
     * l'écran — les associés que le registre connaît, par exemple.
     *
     * ⚠️ Une source inconnue rend une liste **vide** : le clerc verrait un sélecteur sans
     * aucun choix sans pouvoir comprendre pourquoi. Le contrôle H de
     * `verifier-sections-questionnaire.mjs` interdit qu'un `optionsDe` désigne une source que
     * personne ne fournit.
     */
    const optionsDe = (f) => {
        if (f.optionsDe) {
            return (optionsDynamiques[f.optionsDe] ?? []).map(o =>
                (typeof o === 'string' ? { valeur: o, label: o } : o));
        }

        return (f.options ?? []).map(o => ({ valeur: o, label: o }));
    };

    /**
     * Ce champ est-il en saisie libre sur cette ligne ?
     *
     * Un entrant ne figure dans aucune liste : il faut pouvoir sortir du sélecteur. Le
     * marqueur est posé **par ligne et par champ** (`__libre_associe`), comme
     * `__saisieLibre` l'est pour l'identité d'une personne.
     */
    const enSaisieLibre = (item, f) => !!item?.[`__libre_${f.id}`];
    const [creatingForIndex, setCreatingForIndex] = useState(null);
    const [editingIndex, setEditingIndex] = useState(null);
    const [previewKey, setPreviewKey] = useState(null);
    const togglePreview = (partieId, categorie) => {
        const key = `${partieId}:${categorie}`;
        setPreviewKey(k => k === key ? null : key);
    };

    const emptyItem = () => Object.fromEntries(fields.map(f => [f.id, '']));

    const addItem = () => {
        if (value.length >= max) return;
        onChange([...value, emptyItem()]);
    };

    const removeItem = (idx) => {
        if (value.length <= min) return;
        onChange(value.filter((_, i) => i !== idx));
        onLigneRetiree?.(idx);
    };

    const updateItem = (idx, fieldId, fieldValue) => {
        const next = value.map((item, i) =>
            i === idx ? completerLigne(fieldDef.completer, { ...item, [fieldId]: fieldValue }, fieldId) : item
        );
        onChange(next);
    };

    /**
     * Rattache une fiche client à cette ligne.
     *
     * On conserve l'objet client complet dans `item.client` — avant, seul
     * `client_id` était gardé et la carte du sélecteur devait reconstruire un
     * pseudo-client depuis les champs de la ligne, d'où un affichage appauvri.
     *
     * `mapClientToRepeatableItem` reste appliqué pour que `donnees` porte les clés
     * attendues par les modèles Word même avant l'enregistrement (aperçu, étape
     * récapitulative) ; côté serveur, ClientProjectionService fait autorité.
     */
    const applyClient = (idx, client) => {
        const precedente = value[idx]?.client;
        // Changer de titulaire, c'est aussi remplacer son identité : ce que la nouvelle fiche
        // ne porte pas doit disparaître, sinon le lieu de naissance et le numéro de pièce du
        // précédent restent dans la ligne, masqués par la fiche donc invisibles.
        const remplacement = !!precedente && precedente.id !== client.id;
        if (remplacement) onPersonneChangee?.(idx, 'partie');
        const fieldIds = fields.map(f => f.id);
        const mapped = mapClientToRepeatableItem(client, fieldIds, '', { remplacement });
        // Ce que le registre sait déjà de cette personne — ses parts, aujourd'hui. Ce module
        // n'en connaît ni le nom ni le sens : l'écran fournit la lecture, et on ne retient que
        // les clés que ce bloc déclare (voir valeursDuRegistrePour).
        const duRegistre = filtrerAuxChamps(valeursRegistre?.(client), fieldIds, value[idx], remplacement);
        const next = value.map((item, i) =>
            i === idx ? { ...item, ...mapped, ...duRegistre, client, client_id: client.id, __saisieLibre: false } : item
        );
        onChange(next);
    };

    /*
     * ⚠️ **Détacher une fiche, c'est aussi rendre ses pièces** — corrigé le 2026-12-10.
     *
     * Rattacher une fiche reprend d'office les pièces déjà fournies par cette personne
     * (« déjà fournie le … · reprise à la création »). Les **remplacer** purgeait bien les
     * anciennes, via `onPersonneChangee`. Les **détacher** ne purgeait rien : le sélecteur
     * redevenait vide, et les pièces du précédent restaient listées en dessous, cochées, prêtes
     * à partir au serveur rattachées à personne. L'étude l'a signalé en montrant un mandataire
     * retiré dont les pièces étaient toujours là.
     *
     * Même purge que le remplacement, donc, et au même endroit logique : ce qui suivait une
     * personne la suit jusqu'au bout.
     */
    const unlinkClient = (idx) => {
        onPersonneChangee?.(idx, 'partie');
        const next = value.map((item, i) => {
            if (i !== idx) return item;
            const { client_id, client, ...rest } = item;
            return rest;
        });
        onChange(next);
    };

    const toggleSaisieLibre = (idx, actif) => {
        const next = value.map((item, i) => {
            if (i !== idx) return item;
            if (!actif) return { ...item, __saisieLibre: false };
            // Renoncer à la fiche : garder le lien laisserait deux vérités pour
            // la même personne sur cette ligne.
            const { client_id, client, ...rest } = item;
            return { ...rest, __saisieLibre: true };
        });
        onChange(next);
    };

    /**
     * Champs à afficher pour une ligne. Dès qu'une fiche est rattachée, l'identité
     * disparaît (portée par la fiche, résumée dans la carte) et seules les données
     * propres à l'acte restent : nombre de parts, fonction au CA, apport…
     */
    const champsAffichables = (item) => {
        const visibles = getVisibleFields(fields, item);
        if (!clientRole) return visibles;

        // Décidé **par personne** : une ligne peut en porter deux, l'associé et son
        // représentant, chacune avec ou sans fiche. Rattacher celle de l'associé ne doit pas
        // faire disparaître les champs du mandataire, qui n'en a pas. Même règle que dans
        // Create.jsx et dans la modale de Show.jsx — les trois moteurs de rendu doivent la
        // partager, c'est un point de contrôle du dépôt.
        const fichesLiees = {
            partie: item.client ?? null,
            representant: item.representant_client ?? null,
            representantLibre: representantLibreDeLigne(item),
        };

        return visibles.filter(f => !identiteMasquee(f.id, fichesLiees));
    };

    // Champs d'identité obligatoires que la fiche rattachée ne renseigne pas : ils
    // sont masqués, donc invisiblement bloquants sans ce rappel (voir Create.jsx).
    const champsManquants = (item, personne = 'partie') => {
        const fiche = personne === 'representant' ? item.representant_client : item.client;
        if (!clientRole || !fiche) return [];

        return getVisibleFields(fields, item)
            .filter(f => f.required
                && estChampIdentite(f.id)
                && personneDuChamp(f.id) === personne
                && !item[f.id])
            .map(f => f.label);
    };

    /**
     * L'état des modales porte soit un index nu (la personne de la ligne), soit
     * `{ idx, cible }` (son représentant). Normalisé ici, à un seul endroit.
     */
    const cibleCreation = (etat) =>
        (typeof etat === 'object' && etat !== null) ? etat : { idx: etat, cible: 'partie' };

    const ficheEnEdition = () => {
        if (editingIndex === null) return null;
        const { idx, cible } = cibleCreation(editingIndex);
        return (cible === 'representant' ? value[idx]?.representant_client : value[idx]?.client) ?? null;
    };

    /**
     * Ce que la ligne reprendra encore de la fiche ouverte dans le modal — signalé, sans bloquer.
     * Même calcul que les sections scalaires (`manquantsPourFiche`), en mode « ligne de bloc ».
     */
    const attendusPour = (etat) => {
        if (etat === null || !clientRole) return null;
        const { idx, cible } = cibleCreation(etat);

        return (fiche) => manquantsPourFiche({
            champs: fields,
            client: fiche,
            valeurs: value[idx] ?? {},
            prefixe: null,
            personne: cible === 'representant' ? 'representant' : 'partie',
        });
    };

    /** Rattache une fiche au représentant de CETTE ligne — miroir exact de `applyClient`. */
    const applyClientRepresentant = (idx, client) => {
        const precedente = value[idx]?.representant_client;
        const remplacement = !!precedente && precedente.id !== client.id;
        if (remplacement) onPersonneChangee?.(idx, 'representant');
        const mapped = mapClientToRepeatableItem(client, fields.map(f => f.id), 'repr_', { remplacement });
        onChange(value.map((item, i) =>
            i === idx
                ? { ...item, ...mapped, representant_client: client, representant_client_id: client.id, __saisieLibreRepr: false }
                : item
        ));
    };

    /** Détacher le mandataire : ses pièces s'en vont avec lui (voir `unlinkClient`). */
    const unlinkClientRepresentant = (idx) => {
        onPersonneChangee?.(idx, 'representant');
        onChange(value.map((item, i) => {
            if (i !== idx) return item;
            const { representant_client, representant_client_id, ...reste } = item;
            return { ...reste, __saisieLibreRepr: false };
        }));
    };

    /** « Saisir sans fiche client » pour le représentant de cette ligne — miroir des sections. */
    const toggleSaisieLibreRepresentant = (idx, actif) => {
        if (value[idx]?.representant_client) onPersonneChangee?.(idx, 'representant');
        onChange(value.map((item, i) => {
            if (i !== idx) return item;
            const { representant_client, representant_client_id, ...reste } = item;
            return { ...reste, __saisieLibreRepr: actif };
        }));
    };

    if (readOnly) {
        return (
            <div className="space-y-3">
                {value.map((item, idx) => (
                    <div key={idx} className="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-seal">
                            {label} {idx + 1}
                        </p>
                        <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                            {getVisibleFields(fields, item).map(f => item[f.id] ? (
                                <div key={f.id} className="contents">
                                    <dt className="text-gray-500">{f.label}</dt>
                                    <dd className={`text-gray-900 ${f.mono ? 'font-ref' : ''}`}>{item[f.id]}</dd>
                                </div>
                            ) : null)}
                        </dl>
                    </div>
                ))}
            </div>
        );
    }

    return (
        <div className="space-y-3">
            <AnimatePresence initial={false}>
                {value.map((item, idx) => (
                    <motion.div
                        key={idx}
                        initial={{ opacity: 0, y: -6 }}
                        animate={{ opacity: 1, y: 0 }}
                        exit={{ opacity: 0, y: -6 }}
                        transition={{ duration: 0.18 }}
                        className="rounded-lg border border-seal-light bg-white p-4 shadow-sm"
                    >
                        <div className="mb-3 flex items-center justify-between">
                            <span className="flex items-center gap-2 text-sm font-semibold text-seal">
                                {label} {idx + 1}
                                {/* ⚠️ La reprise se **voit**, et l'écart aussi. La composition du
                                    registre peut être périmée — elle n'est mise à jour qu'au
                                    retour de la formalité RCCM — et un préremplissage muet serait
                                    le réalignement silencieux que le dépôt refuse ailleurs. Dès
                                    que le clerc change les parts, la ligne rappelle ce que le
                                    registre disait : il n'a pas à s'en souvenir, et la relecture
                                    le voit aussi. */}
                                <MentionRegistre item={item} />
                            </span>
                            {value.length > min && (
                                <button
                                    type="button"
                                    onClick={() => removeItem(idx)}
                                    className="flex items-center gap-1 rounded px-2 py-1 text-xs text-red-600 hover:bg-red-50"
                                >
                                    <Trash2 className="h-3.5 w-3.5" />
                                    Supprimer
                                </button>
                            )}
                        </div>

                        {(() => {
                        const grille = (
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            {champsAffichables(item).map(f => (
                                /*
                                 * `id` et `data-champ` : l'ancre d'un champ de ligne.
                                 *
                                 * Aucun champ de ce rendu n'en portait — les lignes étaient le
                                 * seul endroit du questionnaire où `allerAuBlocant()` n'avait
                                 * rien à viser. Depuis que `blocantsEtape` énumère les champs
                                 * obligatoires des lignes (2026-11-27), le panneau doit pouvoir y
                                 * défiler : la clé est la même des deux côtés, `bloc.index.champ`.
                                 */
                                <div key={f.id} id={`${fieldDef.id}.${idx}.${f.id}`} data-champ>
                                    {/*
                                      * ⚠️ Une case à cocher, et non le repli `<Input type="text">`.
                                      *
                                      * `RepeatableGroup` ne connaissait aucune branche `checkbox` : les six
                                      * `est_represente` des blocs répétables (SARL, SAS, SNC, et les cédants,
                                      * cessionnaires et souscripteurs d'une modification) tombaient sur le repli
                                      * texte. Le résultat avait l'air d'un champ normal, et il était **sans
                                      * issue** : la valeur devenait une chaîne, `showIf: { equals: true }`
                                      * échouait donc, « À quel titre » et l'identité du mandataire ne
                                      * s'affichaient jamais — alors que `item.est_represente &&` plus bas, qui
                                      * lit la véracité JavaScript, ouvrait bien la fiche du représentant. Une
                                      * fiche rattachée là suffisait à faire partir `represente_par_cle` sans son
                                      * motif, et le serveur refusait en 422 un formulaire que rien à l'écran ne
                                      * permettait de corriger. C'est le mur qu'a rencontré l'étude le
                                      * 2026-11-27.
                                      *
                                      * Aucune donnée à reprendre : au 2026-11-27, aucune ligne en base ne porte
                                      * `est_represente` — la représentation dans un bloc répétable n'avait
                                      * jamais pu aboutir.
                                      */}
                                    {f.type === 'checkbox' ? (
                                        <div className="flex items-start gap-2.5 pt-1">
                                            <input
                                                type="checkbox"
                                                id={`${fieldDef.id}.${idx}.${f.id}.case`}
                                                checked={!!item[f.id]}
                                                disabled={!!f.readonly}
                                                onChange={e => updateItem(idx, f.id, e.target.checked)}
                                                className="mt-0.5 h-4 w-4 rounded border-slate-300 text-seal focus:ring-seal"
                                            />
                                            <label
                                                htmlFor={`${fieldDef.id}.${idx}.${f.id}.case`}
                                                className="cursor-pointer text-sm leading-snug text-slate-700"
                                            >
                                                {f.label}
                                                {f.required && <span className="ml-1 text-danger">*</span>}
                                                {f.note && (
                                                    <span className="mt-0.5 block text-xs font-normal text-slate-500">{f.note}</span>
                                                )}
                                            </label>
                                        </div>
                                    ) : (
                                    <>
                                    <Label className="mb-1 block text-xs text-gray-600">
                                        {f.label}
                                        {f.required && <span className="ml-1 text-red-500">*</span>}
                                        {/* ⚠️ `readonly` n'était **pas lu ici**. `ChampQuestionnaire`
                                            l'honore pour les champs scalaires, ce rendu-ci l'ignorait :
                                            un champ calculé dans un bloc répétable restait librement
                                            éditable, et une saisie à la main écrasait le calcul sans
                                            rien dire. C'est ce qui empêchait de calculer le
                                            pourcentage de la répartition. */}
                                        {f.readonly && (
                                            <span className="ml-1.5 text-[10px] font-normal text-slate-400">calculé</span>
                                        )}
                                    </Label>
                                    {f.type === 'select' && !enSaisieLibre(item, f) ? (
                                        <>
                                            <select
                                                value={item[f.id] ?? ''}
                                                onChange={e => updateItem(idx, f.id, e.target.value)}
                                                disabled={!!f.readonly}
                                                className="w-full rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm focus:border-seal focus:outline-none focus:ring-1 focus:ring-seal disabled:bg-slate-50 disabled:text-slate-500"
                                            >
                                                <option value="">— Choisir —</option>
                                                {optionsDe(f).map(opt => (
                                                    <option key={opt.valeur} value={opt.valeur}>
                                                        {opt.label}{opt.origine === 'registre' ? ' — au registre' : ''}
                                                    </option>
                                                ))}
                                                {/* Une valeur héritée d'un dossier antérieur peut ne plus
                                                    figurer dans la liste. L'offrir quand même évite de
                                                    l'effacer en silence à la première ouverture. */}
                                                {item[f.id] && !optionsDe(f).some(o => o.valeur === item[f.id]) && (
                                                    <option value={item[f.id]}>{item[f.id]}</option>
                                                )}
                                            </select>
                                            {f.saisieLibreAutorisee && !readOnly && (
                                                <button
                                                    type="button"
                                                    onClick={() => updateItem(idx, `__libre_${f.id}`, true)}
                                                    className="mt-1 text-[11px] text-seal hover:underline"
                                                >
                                                    Saisir un autre nom
                                                </button>
                                            )}
                                        </>
                                    ) : f.type === 'select' ? (
                                        /* Échappement : la personne n'est dans aucune liste — un
                                           entrant, typiquement. On revient au texte, en le disant. */
                                        <>
                                            <Input
                                                type="text"
                                                value={item[f.id] ?? ''}
                                                onChange={e => updateItem(idx, f.id, e.target.value)}
                                                placeholder={f.placeholder ?? ''}
                                                className="text-sm"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => updateItem(idx, `__libre_${f.id}`, false)}
                                                className="mt-1 text-[11px] text-seal hover:underline"
                                            >
                                                Revenir à la liste
                                            </button>
                                        </>
                                    ) : f.type === 'date' ? (
                                        <DateField
                                            value={item[f.id] ?? ''}
                                            onValueChange={val => updateItem(idx, f.id, val)}
                                            disabled={!!f.readonly}
                                            className="text-sm"
                                        />
                                    ) : f.type === 'time' ? (
                                        <Input
                                            type="time"
                                            value={normaliserHeure(item[f.id]) ?? ''}
                                            onChange={e => updateItem(idx, f.id, e.target.value)}
                                            className="w-36 text-sm font-ref"
                                        />
                                    ) : f.type === 'textarea' ? (
                                        <textarea
                                            rows={3}
                                            value={item[f.id] ?? ''}
                                            onChange={e => updateItem(idx, f.id, e.target.value)}
                                            placeholder={f.placeholder ?? ''}
                                            className="w-full rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm focus:border-seal focus:outline-none focus:ring-1 focus:ring-seal"
                                        />
                                    ) : f.type === 'number' ? (
                                        <NumberField
                                            decimals={f.decimals ?? 0}
                                            value={item[f.id] ?? ''}
                                            onValueChange={val => updateItem(idx, f.id, val)}
                                            placeholder={f.placeholder ?? ''}
                                            disabled={!!f.readonly}
                                            className={`text-sm ${f.mono ? 'font-ref' : ''} ${f.readonly ? 'bg-slate-50 text-slate-500' : ''}`}
                                        />
                                    ) : f.type === 'year' ? (
                                        <Input
                                            type="text"
                                            inputMode="numeric"
                                            maxLength={4}
                                            value={item[f.id] ?? ''}
                                            onChange={e => {
                                                const v = e.target.value.replace(/\D/g, '').slice(0, 4);
                                                updateItem(idx, f.id, v);
                                            }}
                                            placeholder={f.placeholder ?? ''}
                                            className={`text-sm ${f.mono ? 'font-ref' : ''}`}
                                        />
                                    ) : f.type === 'tel' ? (
                                        <PhoneField
                                            value={item[f.id] ?? ''}
                                            onValueChange={val => updateItem(idx, f.id, val)}
                                            placeholder={f.placeholder ?? ''}
                                            disabled={!!f.readonly}
                                            className="text-sm"
                                        />
                                    ) : (
                                        <Input
                                            type={f.type === 'email' ? 'email' : 'text'}
                                            value={item[f.id] ?? ''}
                                            onChange={e => updateItem(idx, f.id, e.target.value)}
                                            placeholder={f.placeholder ?? ''}
                                            disabled={!!f.readonly}
                                            className={`text-sm ${f.mono ? 'font-ref' : ''} ${f.readonly ? 'bg-slate-50 text-slate-500' : ''}`}
                                        />
                                    )}
                                    {f.note && <p className="mt-1 text-[11px] text-slate-500">{f.note}</p>}
                                    </>
                                    )}
                                    <MotifLigne motif={motifs?.get(`${fieldDef.id}.${idx}.${f.id}`)} />
                                </div>
                            ))}
                        </div>
                        );

                        if (!clientRole) return grille;

                        // Chaque ligne désigne une personne du répertoire : son identité
                        // vient de sa fiche, seules les données propres à l'acte de cette
                        // ligne (nombre de parts, fonction…) restent saisissables ici.
                        return (
                            <ClientRoleSection
                                roleLabel={`${label} ${idx + 1}`}
                                nature={natureAttendue(fields)}
                                linked={item.client ?? null}
                                onSelect={(client) => applyClient(idx, client)}
                                onUnlink={() => unlinkClient(idx)}
                                onCreateNew={() => setCreatingForIndex(idx)}
                                onEditClient={() => setEditingIndex(idx)}
                                personnesDuDossier={personnesDuDossier}
                                champsManquants={champsManquants(item)}
                                saisieLibre={!!item.__saisieLibre}
                                onToggleSaisieLibre={(v) => toggleSaisieLibre(idx, v)}
                                readOnly={readOnly}
                            >
                                {grille}

                                {/* Le représentant de cette ligne. Imbriqué dans sa carte parce
                                    qu'il est un mode de comparution de cette personne-là, et non
                                    une ligne de plus au bloc : ajouter un associé et lui donner un
                                    mandataire sont deux gestes différents. */}
                                {item.est_represente && !representeParUnHeritier(item) && (
                                    <div className="mt-3 border-l-2 border-seal/25 pl-3">
                                        <ClientRoleSection
                                            roleLabel={libelleRepresentant(item.representation_motif)}
                                            linked={item.representant_client ?? null}
                                            onSelect={(client) => applyClientRepresentant(idx, client)}
                                            onUnlink={() => unlinkClientRepresentant(idx)}
                                            onCreateNew={() => setCreatingForIndex({ idx, cible: 'representant' })}
                                            onEditClient={() => setEditingIndex({ idx, cible: 'representant' })}
                                            personnesDuDossier={personnesDuDossier}
                                            // Une personne ne se représente pas elle-même — y compris
                                            // en la cherchant au répertoire : voir ClientPicker.
                                            interdits={interditsPourRepresentant(item.client)}
                                            champsManquants={champsManquants(item, 'representant')}
                                            saisieLibre={representantLibreDeLigne(item)}
                                            onToggleSaisieLibre={(v) => toggleSaisieLibreRepresentant(idx, v)}
                                            readOnly={readOnly}
                                        />
                                        {/* Ses pièces, choisies dès maintenant. Aucun écran ne les
                                            proposait (2026-11-16, retour R06) : le représentant d'une
                                            ligne naissait sans CNI et bloquait l'Initialisation. Un
                                            représentant déjà enregistré a sa checklist sur la fiche
                                            dossier — on ne la double pas ici. */}
                                        {!readOnly && !item.representant_partie_id && (() => {
                                            const pieces = piecesDuRepresentant(piecesRequises, item.representant_client?.type);
                                            const cles = Object.keys(pieces);
                                            if (cles.length === 0) return null;
                                            return (
                                                <div className="mt-2 divide-y divide-gray-50">
                                                    {cles.map(cat => {
                                                        const key = `${idx}:${cat}`;
                                                        const previewId = `repr:${key}`;
                                                        return (
                                                            <PieceStagedRow
                                                                key={cat}
                                                                piece={{ label: pieces[cat] }}
                                                                file={stagedPiecesRepr?.[key]}
                                                                fichierBrouillon={piecesBrouillonRepr?.[key]}
                                                                reprise={reprisePour?.({ clientId: item.representant_client?.id, role: piecesRequises?.roleRepresentant, typePersonne: item.representant_client?.type }, cat)}
                                                                onFileSelected={(f) => onStagedPieceReprChange?.(key, f)}
                                                                onRetirerBrouillon={() => onRetirerPieceBrouillonRepr?.(key)}
                                                                isPreviewOpen={previewKey === previewId}
                                                                onTogglePreview={() => setPreviewKey(k => k === previewId ? null : previewId)}
                                                            />
                                                        );
                                                    })}
                                                </div>
                                            );
                                        })()}
                                    </div>
                                )}
                            </ClientRoleSection>
                        );
                        })()}

                        {(() => {
                            const partie = item.partie_id ? partiesById[item.partie_id] : null;
                            const checklist = partie?.piecesChecklist ?? [];
                            
                            // Si partie_id existe, c'est une Partie déjà enregistrée en BDD, on utilise PieceGedRow.
                            if (checklist.length) {
                                return (
                                    <div className="mt-3 pt-3 border-t border-gray-100 divide-y divide-gray-50">
                                        <p className="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-1">
                                            Pièces justificatives requises
                                        </p>
                                        {checklist.map(piece => (
                                            <PieceGedRow
                                                key={piece.categorie}
                                                piece={piece}
                                                peutGerer
                                                isPreviewOpen={previewKey === `${partie.id}:${piece.categorie}`}
                                                onTogglePreview={() => togglePreview(partie.id, piece.categorie)}
                                                uploadUrl={`/parties/${partie.id}/pieces/${piece.categorie}/televerser`}
                                                downloadUrl={`/documents/${piece.id}/download`}
                                            />
                                        ))}
                                    </div>
                                );
                            }

                            // Si partie_id n'existe pas, on est en création (ou ajout de nouvel item).
                            // La règle « rôle (+ type de personne) → pièces » vient du serveur et
                            // n'est plus recomposée ici : cette copie ne couvrait que 3 rôles sur 7,
                            // laissant cédants, cessionnaires, souscripteurs et gérants entrants
                            // sans aucune pièce à l'écran alors que le serveur les exige ensuite.
                            // Le motif compte : une personne représentée doit aussi le titre de son
                            // représentant (procuration…), exigé par le serveur pour sortir
                            // d'Initialisation et jamais demandé ici avant le 2026-11-16 (R06).
                            const piecesRequisesSection = piecesRequisesPour(piecesRequises, {
                                role: clientRole,
                                typeActe, donnees, lignes: value, rang: idx,
                                // Même source que `buildPartiesPayload()` : le serveur exigera le
                                // jeu de la nature transmise, pas celui d'une autre lecture.
                                typePersonne: item.type_personne,
                                motif: item.est_represente
                                    ? MOTIF_REPRESENTATION_PAR_LIBELLE[item.representation_motif]
                                    : undefined,
                            });
                            const piecesKeys = Object.keys(piecesRequisesSection);
                            
                            if (piecesKeys.length > 0) {
                                return (
                                    <div className="mt-3 pt-3 border-t border-gray-100 divide-y divide-gray-50">
                                        <p className="text-xs font-semibold uppercase tracking-wide text-gray-500 mb-1">
                                            Pièces justificatives requises
                                        </p>
                                        {piecesKeys.map(cat => {
                                            const key = `${idx}:${cat}`;
                                            const file = stagedPieces?.[key];
                                            return (
                                                <PieceStagedRow
                                                    key={cat}
                                                    piece={{ label: piecesRequisesSection[cat] }}
                                                    file={file}
                                                    fichierBrouillon={piecesBrouillon?.[key]}
                                                    reprise={reprisePour?.({
                                                        clientId: item.client?.id ?? item.client_id,
                                                        role: clientRole,
                                                        typePersonne: item.type_personne,
                                                        motif: item.est_represente
                                                            ? MOTIF_REPRESENTATION_PAR_LIBELLE[item.representation_motif]
                                                            : undefined,
                                                    }, cat)}
                                                    onFileSelected={(f) => onStagedPieceChange?.(key, f)}
                                                    onRetirerBrouillon={() => onRetirerPieceBrouillon?.(key)}
                                                    isPreviewOpen={previewKey === key}
                                                    onTogglePreview={() => setPreviewKey(k => k === key ? null : key)}
                                                />
                                            );
                                        })}
                                    </div>
                                );
                            }
                            return null;
                        })()}
                    </motion.div>
                ))}
            </AnimatePresence>

            {value.length < max && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={addItem}
                    className="flex items-center gap-2 border-dashed border-seal text-seal hover:bg-seal-light"
                >
                    <Plus className="h-4 w-4" />
                    {fieldDef.boutonAjout ?? `Ajouter ${label.toLowerCase()}`}
                </Button>
            )}

            {value.length >= max && (
                <p className="text-xs text-gray-400">Maximum {max} {label.toLowerCase()} atteint.</p>
            )}

            {clientRole && (
                <>
                    <ModalNouveauClient
                        open={creatingForIndex !== null}
                        // Le représentant est une personne : ni nature, ni amorce de société.
                        nature={cibleCreation(creatingForIndex).cible === 'representant' ? null : natureAttendue(fields)}
                        initialValues={creatingForIndex !== null && cibleCreation(creatingForIndex).cible !== 'representant'
                            ? amorceDeFiche(fields, value[cibleCreation(creatingForIndex).idx] ?? {})
                            : undefined}
                        onClose={() => setCreatingForIndex(null)}
                        champsAttendus={attendusPour(creatingForIndex)}
                        contexte={creatingForIndex !== null ? `${label} ${cibleCreation(creatingForIndex).idx + 1}` : null}
                        onCreated={(client) => {
                            // L'état porte soit un index (la personne de la ligne), soit
                            // `{ idx, cible }` (son représentant). Une seule modale pour les
                            // deux : le formulaire de fiche est identique, et deux états
                            // auraient été deux choses à tenir en phase.
                            const { idx, cible } = cibleCreation(creatingForIndex);
                            (cible === 'representant' ? applyClientRepresentant : applyClient)(idx, client);
                            setCreatingForIndex(null);
                            onClientCreated?.(client);
                        }}
                    />
                    {/* Correction en place de la fiche rattachée à cette ligne */}
                    <ModalNouveauClient
                        open={editingIndex !== null}
                        client={ficheEnEdition()}
                        onClose={() => setEditingIndex(null)}
                        champsAttendus={attendusPour(editingIndex)}
                        contexte={editingIndex !== null ? `${label} ${cibleCreation(editingIndex).idx + 1}` : null}
                        onCreated={(client) => {
                            // Réapplique la fiche corrigée sur toutes les lignes qui la
                            // désignent, pas seulement celle éditée — et dans les deux rôles
                            // qu'une ligne peut lui donner : la personne, ou son représentant.
                            const fieldIds = fields.map(f => f.id);
                            onChange(value.map(item => {
                                let suivant = item;
                                if (item.client?.id === client.id) {
                                    suivant = { ...suivant, ...mapClientToRepeatableItem(client, fieldIds), client };
                                }
                                if (item.representant_client?.id === client.id) {
                                    suivant = {
                                        ...suivant,
                                        ...mapClientToRepeatableItem(client, fieldIds, 'repr_'),
                                        representant_client: client,
                                    };
                                }
                                return suivant;
                            }));
                            setEditingIndex(null);
                            onClientCreated?.(client);
                        }}
                    />
                </>
            )}
        </div>
    );
}

/**
 * Le motif de blocage sous un champ de ligne — même forme que `Motif` dans
 * `ChampQuestionnaire`, qui ne rend pas les blocs répétables (il les délègue).
 */
function MotifLigne({ motif }) {
    if (!motif) return null;

    return (
        <p className="mt-1 flex items-center gap-1 text-xs text-danger">
            <AlertCircle className="h-3 w-3 shrink-0" />
            {motif}
        </p>
    );
}
