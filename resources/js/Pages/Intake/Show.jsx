import React, { useEffect, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import GuestPublicLayout from '@/Layouts/GuestPublicLayout';
import { QUESTIONNAIRES, TYPE_ACTE_CODE_MAP, getVisibleFields } from '@/data/questionnaires';
import { getPublicIntakeFields, groupFieldsBySection } from '@/lib/partiesPayload';
import { buildPartieFields } from '@/lib/clientFields';
import { appliquerCalculs, CHAMPS_SOURCES_VALEUR_NOMINALE, valeurNominaleCalculee } from '@/lib/calculsSociete';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Button } from '@/Components/ui/button';
import { ChampQuestionnaire, classesChamp } from '@/Components/Questionnaire/ChampQuestionnaire';
import {
    Upload, Send, CheckCircle2, AlertTriangle, PenLine, ScanLine, Loader2, RotateCcw, X,
} from 'lucide-react';
import { cn } from '@/lib/utils';
import { useBrouillonLocal, dateEtHeure } from '@/lib/enregistrementAutomatique';

function FieldGroup({ fields, formValues, setFormValues, lieux, blocantsParChamp = new Map() }) {
    return (
        <div className="grid grid-cols-1 gap-x-4 gap-y-4 sm:grid-cols-2">
            {fields.map(field => (
                <div key={field.id} data-champ={field.id} className={classesChamp({ field, enDefaut: blocantsParChamp.has(field.id) })}>
                    <ChampQuestionnaire
                        field={field}
                        valeurs={formValues}
                        onPatch={(patch) => setFormValues(prev => ({ ...prev, ...patch }))}
                        motif={blocantsParChamp.get(field.id)}
                        // Le référentiel arrive dans les props de la page : ce formulaire n'est pas
                        // authentifié, aucun point d'entrée ne lui est exposé — et l'ajout d'un lieu
                        // n'y est pas offert, un tiers ne devant pas peupler le référentiel.
                        referentielHorsLigne={lieux}
                    />
                </div>
            ))}
        </div>
    );
}

// Construit l'objet "partie" (nom, cni, telephone, adresse, email) à partir des
// valeurs saisies pour la section du rôle client — gère les deux formes de
// champs : préfixés (pp.*, acq.*…) ou aplatis depuis un bloc répétable
// (nom, cni, telephone… sans préfixe, ex. un associé de SARL).
function buildPartieFromRole(roleFields, formValues, role) {
    if (!roleFields.length) return null;
    const hasPrefix = roleFields[0].id.includes('.');
    const base = hasPrefix
        ? buildPartieFields(null, formValues, roleFields[0].id.split('.')[0])
        : {
            nom: formValues.nom || formValues.prenom_nom || '',
            cni: formValues.cni || formValues.piece_numero || null,
            telephone: formValues.telephone || null,
            adresse: formValues.adresse || formValues.domicile || null,
            email: formValues.email || null,
        };
    return { ...base, role };
}

export default function IntakeShow() {
    // `lieux` : référentiel transmis dans les props plutôt que par un point d'entrée — ce
    // formulaire n'est pas authentifié.
    const { etat, demande, token, lieux = {} } = usePage().props;

    const [mode, setMode] = useState('manuel');
    const [formValues, setFormValues] = useState({});
    const [objet, setObjet] = useState('');
    const [ocrLoading, setOcrLoading] = useState(false);
    const [ocrError, setOcrError] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState({});

    // Ne pas perdre la saisie du client. C'est ici que le risque est le plus grand : jusqu'à
    // 88 champs, aucun compte, un lien ouvert sur un téléphone, et aucun moyen de revenir en
    // arrière. Le brouillon est **local** — un lien public ne doit pas créer d'enregistrements
    // serveur à chaque frappe. Voir `lib/enregistrementAutomatique.js`.
    const { brouillon, reprendre, oublier, enregistreA } = useBrouillonLocal({
        cle: `intake.${token}`,
        valeur: { formValues, objet },
        actif: etat === 'active',
    });
    // `brouillon` non nul suspend l'enregistrement : le dossier n'est « en attente de réponse »
    // que tant qu'il l'est, et `reprendre()` / `oublier()` le relancent tous deux.
    const brouillonAProposer = brouillon && Object.keys(brouillon.valeur?.formValues ?? {}).length > 0;

    // ── Valeur nominale d'une part ───────────────────────────────────────────
    // ⚠️ **Le champ était mort dans ce formulaire.** Il est `readonly` *et* `publicIntake` dans
    // les six questionnaires de création, et `required` dans deux d'entre eux : le client voyait
    // une case grisée, vide, marquée obligatoire, qu'il ne pouvait ni remplir ni faire remplir —
    // le calcul n'existait que dans l'assistant de l'étude. Troisième moteur de rendu, troisième
    // oubli (voir CLAUDE.md). Même module que les deux autres.
    useEffect(
        () => {
            setFormValues(prev => appliquerCalculs(prev, valeurNominaleCalculee(prev)));
        },
        CHAMPS_SOURCES_VALEUR_NOMINALE.map(cle => formValues[cle]),
    );

    const questionnaireKey = demande ? TYPE_ACTE_CODE_MAP[demande.typeActe.code] : null;
    const questionnaire = questionnaireKey ? (QUESTIONNAIRES[questionnaireKey] ?? []) : [];
    const { roleFields: tousRoleFields, roleLabel, extraFields: tousExtraFields, repeatableFieldId } = getPublicIntakeFields(questionnaire, demande?.clientRole);

    // ⚠️ **Les `showIf` sont évalués ici comme dans les deux autres moteurs de rendu.**
    // Ils ne l'étaient pas : `FieldGroup` recevait les champs bruts, si bien que les branches
    // « personne physique » et « personne morale » s'affichaient **ensemble** — nom de jeune
    // fille à côté du numéro RCCM — et que des champs conditionnellement obligatoires étaient
    // exigés **sans condition**, bloquant l'envoi sur une case que le client n'avait aucune
    // raison de remplir.
    //
    // Le dépôt connaissait le défaut : le commentaire de `getPublicIntakeFields()` l'invoque
    // pour exclure toute la représentation du formulaire public. Il le contournait au lieu de
    // le corriger, et CLAUDE.md désigne pourtant ces trois écrans comme un même point de
    // contrôle (`Dossiers/Create`, le modal de `Dossiers/Show`, `Intake/Show`).
    const roleFields  = getVisibleFields(tousRoleFields, formValues);
    const extraFields = getVisibleFields(tousExtraFields, formValues);
    const extraGroups = groupFieldsBySection(extraFields);

    const officeNom = 'Ayelema'; // branding statique côté page publique (pas de session pour lire les Settings)

    if (etat !== 'active') {
        const messages = {
            invalide: { icon: AlertTriangle, title: 'Lien invalide', text: "Ce lien de demande n'existe pas ou a été révoqué." },
            expiree:  { icon: AlertTriangle, title: 'Lien expiré', text: "Ce lien n'est plus valide. Merci de contacter l'office pour en obtenir un nouveau." },
            soumise:  { icon: CheckCircle2,  title: 'Demande transmise', text: "Merci, vos informations ont bien été transmises à l'office. Nous reviendrons vers vous prochainement." },
        };
        const m = messages[etat] ?? messages.invalide;
        const Icon = m.icon;
        return (
            <GuestPublicLayout officeNom={officeNom}>
                <Head title={m.title} />
                <div className="text-center py-6">
                    <Icon className={cn('h-10 w-10 mx-auto mb-3', etat === 'soumise' ? 'text-success' : 'text-amber-500')} />
                    <h1 className="font-serif text-heading text-ink mb-1">{m.title}</h1>
                    <p className="text-sm text-slate-500">{m.text}</p>
                </div>
            </GuestPublicLayout>
        );
    }

    const handleFichier = async (e) => {
        const file = e.target.files[0];
        if (!file) return;
        setOcrLoading(true);
        setOcrError(false);

        const champs = [...roleFields, ...extraFields].map(f => ({ id: f.id, label: f.label }));
        const fd = new FormData();
        fd.append('fichier', file);
        champs.forEach((c, i) => {
            fd.append(`champs[${i}][id]`, c.id);
            fd.append(`champs[${i}][label]`, c.label);
        });

        try {
            const { data } = await axios.post(`/intake/${token}/ocr`, fd);
            if (data.donnees && Object.keys(data.donnees).length > 0) {
                setFormValues(prev => ({ ...prev, ...data.donnees }));
            } else {
                setOcrError(true);
            }
        } catch (err) {
            setOcrError(true);
        } finally {
            setOcrLoading(false);
        }
    };

    const canSubmit = objet.trim().length > 0 && (roleFields.length === 0 || roleFields.filter(f => f.required).every(f => formValues[f.id]));

    const handleSubmit = () => {
        setSubmitting(true);

        const pick = (fields) => Object.fromEntries(
            fields.map(f => [f.id, formValues[f.id]]).filter(([, v]) => v !== undefined && v !== '' && v !== null)
        );

        const donnees = pick(extraFields);
        const roleValues = pick(roleFields);
        if (repeatableFieldId) {
            donnees[repeatableFieldId] = [roleValues];
        } else {
            Object.assign(donnees, roleValues);
        }

        const partie = buildPartieFromRole(roleFields, formValues, demande.clientRole);

        router.post(`/intake/${token}`, {
            objet,
            donnees,
            parties: partie && partie.nom ? [partie] : [],
            source: mode,
        }, {
            // Transmise : le brouillon n'a plus lieu d'être. Sans cet oubli, rouvrir le lien
            // reproposerait une saisie déjà envoyée.
            onSuccess: () => oublier(),
            onError: (errs) => { setErrors(errs); setSubmitting(false); },
            onFinish: () => setSubmitting(false),
        });
    };

    return (
        <GuestPublicLayout officeNom={officeNom}>
            <Head title="Compléter votre dossier" />

            <div className="space-y-5">
                <div>
                    <h1 className="font-serif text-heading text-ink">Compléter vos informations</h1>
                    <p className="text-sm text-slate-500 mt-1">
                        {demande.typeActe.label}
                        {roleLabel && <> — <span className="font-medium">{roleLabel}</span></>}
                    </p>
                </div>

                {/* Reprise d'une saisie interrompue. **Proposée, jamais appliquée d'office** :
                    le client doit voir de quand elle date avant de la reprendre — voir
                    `lib/enregistrementAutomatique.js`. */}
                {brouillonAProposer && (
                    <div className="flex flex-col gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 sm:flex-row sm:items-center sm:justify-between">
                        <p className="text-sm text-amber-900">
                            Vous aviez commencé à remplir ce formulaire
                            {brouillon.a ? ` ${dateEtHeure(brouillon.a)}` : ''}.
                        </p>
                        <div className="flex shrink-0 items-center gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    const repris = reprendre() ?? {};
                                    setFormValues(repris.formValues ?? {});
                                    setObjet(repris.objet ?? '');
                                }}
                            >
                                <RotateCcw className="h-3.5 w-3.5" /> Reprendre ma saisie
                            </Button>
                            <Button
                                variant="ghost"
                                size="sm"
                                className="text-amber-900"
                                onClick={oublier}
                            >
                                <X className="h-3.5 w-3.5" /> Repartir de zéro
                            </Button>
                        </div>
                    </div>
                )}

                {/* Bascule saisie manuelle / scan */}
                <div className="flex items-center gap-1 border border-slate-200 rounded-lg p-1 bg-slate-50 w-fit">
                    <button
                        type="button"
                        onClick={() => setMode('manuel')}
                        className={cn('flex items-center gap-1.5 text-sm px-3 py-1.5 rounded-md transition-colors', mode === 'manuel' ? 'bg-white shadow-sm text-ink font-medium' : 'text-slate-500')}
                    >
                        <PenLine className="h-3.5 w-3.5" /> Saisir moi-même
                    </button>
                    <button
                        type="button"
                        onClick={() => setMode('ocr')}
                        className={cn('flex items-center gap-1.5 text-sm px-3 py-1.5 rounded-md transition-colors', mode === 'ocr' ? 'bg-white shadow-sm text-ink font-medium' : 'text-slate-500')}
                    >
                        <ScanLine className="h-3.5 w-3.5" /> Scanner un document
                    </button>
                </div>

                {mode === 'ocr' && (
                    <div className="rounded-lg border border-dashed border-slate-300 p-4 bg-slate-50/50">
                        <label className="flex flex-col items-center gap-2 cursor-pointer text-center">
                            {ocrLoading ? (
                                <Loader2 className="h-6 w-6 text-seal animate-spin" />
                            ) : (
                                <Upload className="h-6 w-6 text-slate-400" />
                            )}
                            <span className="text-sm text-slate-600">
                                {ocrLoading ? 'Analyse en cours…' : 'Photographiez votre pièce d\'identité ou une fiche déjà remplie'}
                            </span>
                            <span className="text-xs text-slate-400">JPG, PNG ou PDF — 10 Mo max</span>
                            <input type="file" accept=".jpg,.jpeg,.png,.pdf" className="hidden" onChange={handleFichier} disabled={ocrLoading} />
                        </label>
                        {ocrError && (
                            <p className="text-xs text-danger-text mt-2 text-center">
                                La lecture automatique a échoué — vérifiez les champs ci-dessous et complétez-les manuellement.
                            </p>
                        )}
                        {!ocrLoading && Object.keys(formValues).length > 0 && (
                            <p className="text-xs text-success mt-2 text-center">
                                Champs pré-remplis — merci de les relire avant d'envoyer.
                            </p>
                        )}
                    </div>
                )}

                {roleFields.length > 0 && (
                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <FieldGroup fields={roleFields} formValues={formValues} setFormValues={setFormValues} lieux={lieux} />
                    </div>
                )}

                {extraGroups.map((group, gi) => (
                    <div key={gi} className="rounded-lg border border-slate-200 bg-white p-4">
                        {group.name && <p className="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-3">{group.name}</p>}
                        <FieldGroup fields={group.fields} formValues={formValues} setFormValues={setFormValues} lieux={lieux} />
                    </div>
                ))}

                <div className="rounded-lg border border-slate-200 bg-white p-4">
                    <Label htmlFor="objet">Objet de votre demande <span className="text-danger">*</span></Label>
                    <textarea
                        id="objet"
                        rows={3}
                        placeholder="Décrivez brièvement ce que vous souhaitez faire…"
                        value={objet}
                        onChange={e => setObjet(e.target.value)}
                        className="mt-1.5 w-full text-sm rounded-lg border border-slate-200 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-seal resize-none"
                    />
                    {errors.objet && <p className="text-xs text-danger mt-1">{errors.objet}</p>}
                </div>

                <div className="space-y-2">
                    <Button variant="seal" size="lg" className="w-full" onClick={handleSubmit} disabled={!canSubmit || submitting}>
                        <Send className="h-4 w-4" />
                        {submitting ? 'Envoi en cours…' : 'Envoyer ma demande'}
                    </Button>
                    {/* Dire que c'est conservé, sinon personne ne le sait — et le dire sans
                        promettre plus que ce qui est fait : c'est ce navigateur, pas un compte. */}
                    {enregistreA && (
                        <p className="text-center text-xs text-slate-400">
                            Votre saisie est conservée dans ce navigateur. Vous pouvez fermer cette page et revenir plus tard.
                        </p>
                    )}
                </div>
            </div>
        </GuestPublicLayout>
    );
}
