import { AlertCircle } from 'lucide-react';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { DateField } from '@/Components/ui/date-field';
import { NumberField } from '@/Components/ui/number-field';
import { PhoneField } from '@/Components/ui/phone-field';
import { LieuSelect } from '@/Components/ui/lieu-select';
import { ChampVerrouille } from '@/Components/ui/champ-verrouille';
import { roleGeo, patchGeo } from '@/data/questionnaires';
import { cn } from '@/lib/utils';
import { decouperActivites } from '@/lib/objetSocial';
import { normaliserHeure } from '@/lib/heures';

/**
 * Le rendu d'un champ de questionnaire — **un seul détenteur**, pour les trois écrans qui en
 * affichent : l'assistant de création, le modal « Modifier le questionnaire » et le formulaire
 * public d'intake.
 *
 * ⚠️ **Raison d'être : la duplication coûtait un défaut par manœuvre.** Ces ~380 lignes étaient
 * recopiées trois fois, et quatre comportements de suite n'ont été implémentés que d'un côté :
 *
 *   - `checkbox_group` — absent de deux écrans sur trois ;
 *   - la cascade géo — ajoutée à l'assistant seul ;
 *   - `readonly` — le champ « Pays » restait **modifiable dans l'assistant** alors qu'il était
 *     verrouillé dans le modal et sur le formulaire public ;
 *   - la cohérence des dates — nulle part, alors que la fiche client la contrôlait.
 *
 * Chaque fois, l'étude l'a découvert à l'usage. Un contrôle ajouté ici vaut désormais dans les trois
 * écrans par construction, et `PariteRenduQuestionnaireTest` interdit qu'un écran redéclare son
 * propre rendu.
 *
 * **Ce qui reste délégué**, et pourquoi : `repeatable` et `checkbox_group` portent un câblage propre
 * à chaque écran — pool de clients et pièces en attente dans l'assistant, exclusions de
 * modification, aplatissement d'un rôle unique à l'intake. Les uniformiser de force aurait produit
 * une abstraction qui mentirait sur son contenu ; ils passent donc par `rendreRepeatable` et
 * `rendreChoixMultiple`, explicitement.
 */
export function ChampQuestionnaire({
    field,
    valeurs = {},
    onPatch,
    /** Message de blocage à afficher sous le champ (voir `blocantsEtape`). */
    motif = null,
    /** Écrans authentifiés : l'ajout d'un lieu au référentiel y est offert, jamais sur l'intake. */
    peutAjouter = false,
    /** Intake : le référentiel arrive dans les props de la page, aucun point d'entrée n'étant exposé. */
    referentielHorsLigne = null,
    /** Remonte le nombre d'options d'un champ géo, pour que le blocant dise la même chose. */
    onNombreOptions = null,
    rendreChoixMultiple = null,
    rendreRepeatable = null,
    /** Listes calculées par l'écran, pour les champs qui déclarent `optionsDe`. */
    optionsDynamiques = {},
    disabled = false,
    /**
     * Préfixe des `id` DOM. Le modal d'édition s'ouvre **au-dessus** de la fiche, qui rend déjà les
     * mêmes champs : sans préfixe, deux éléments porteraient le même `id` et les `<label>` de la
     * modale pointeraient vers les contrôles cachés derrière elle.
     */
    idPrefix = '',
}) {
    const value = valeurs[field.id];
    const geo = roleGeo(field.id);
    const domId = idPrefix + field.id;

    const changer = (v) => onPatch({ [field.id]: v });

    // ── Cases à cocher : le libellé est à droite, pas au-dessus ──────────────
    if (field.type === 'checkbox' || field.type === 'checkbox_required') {
        return (
            <div className="py-0.5">
                <div className="flex items-center gap-2.5">
                    <input
                        type="checkbox"
                        id={domId}
                        checked={!!value}
                        disabled={disabled}
                        onChange={(e) => changer(e.target.checked)}
                        className="h-4 w-4 rounded border-slate-300 text-seal focus:ring-seal"
                    />
                    <label htmlFor={domId} className="cursor-pointer text-sm leading-snug text-slate-700">
                        {field.label}
                        {field.required && <span className="ml-1 text-danger">*</span>}
                    </label>
                </div>
                <Note field={field} className="ml-6 mt-1" />
                <Avertissement field={field} value={value} className="ml-6 mt-1" />
                <Motif motif={motif} className="ml-6" />
            </div>
        );
    }

    return (
        <div className="space-y-1.5">
            <Label htmlFor={domId}>
                {field.label}
                {field.required && <span className="ml-1 text-danger">*</span>}
            </Label>

            <ValeurActuelle field={field} valeurs={valeurs} />

            <Note field={field} />

            <Controle
                field={field}
                domId={domId}
                value={value}
                valeurs={valeurs}
                geo={geo}
                onPatch={onPatch}
                changer={changer}
                peutAjouter={peutAjouter}
                referentielHorsLigne={referentielHorsLigne}
                onNombreOptions={onNombreOptions}
                rendreChoixMultiple={rendreChoixMultiple}
                rendreRepeatable={rendreRepeatable}
                optionsDynamiques={optionsDynamiques}
                disabled={disabled}
            />

            <Avertissement field={field} value={value} />
            <PartDuTotal field={field} valeurs={valeurs} />
            <PrixUnitaire field={field} valeurs={valeurs} />

            <Motif motif={motif} />
        </div>
    );
}

/** Le contrôle de saisie proprement dit, par type. */
function Controle({
    field, domId, value, valeurs, geo, onPatch, changer, peutAjouter,
    referentielHorsLigne, onNombreOptions, rendreChoixMultiple, rendreRepeatable, disabled,
    optionsDynamiques = {},
}) {
    // ── Lieu du référentiel ──────────────────────────────────────────────────
    // Le rôle vient de TRIPLETS_GEO, **jamais du suffixe du nom** :
    // `bien.livre_foncier_ville` finit par « ville » sans être un lieu du référentiel.
    if (geo) {
        const parentNom = geo.parentField ? (valeurs[geo.parentField] || null) : null;

        // Hors ligne, le référentiel est un dictionnaire par niveau : on y filtre le parent, ce que
        // le point d'entrée fait côté serveur pour les écrans authentifiés.
        const options = referentielHorsLigne
            ? (referentielHorsLigne[geo.niveau] ?? []).filter(l => (geo.parentField ? l.parent === parentNom : true))
            : null;

        return (
            <LieuSelect
                id={domId}
                niveau={geo.niveau}
                parentNom={parentNom}
                value={value || ''}
                // `patchGeo` remet à zéro les niveaux inférieurs : changer de ville ne doit pas
                // laisser en place une commune qui appartient à une autre.
                onChange={(val) => onPatch(patchGeo(field.id, val))}
                peutAjouter={peutAjouter}
                lieuxInitiaux={options}
                onNombreOptions={onNombreOptions}
                disabled={disabled}
            />
        );
    }

    if (field.type === 'checkbox_group') {
        return rendreChoixMultiple ? rendreChoixMultiple(field) : null;
    }

    if (field.type === 'repeatable') {
        if (!rendreRepeatable) return null;

        /*
         * L'enveloppe ne sert qu'à porter l'**ancre** du bloc.
         *
         * Un bloc répétable est rendu par l'écran appelant (`rendreRepeatable`), qui ne pose
         * aucun identifiant : l'ancre d'un blocant de somme ne désignait donc rien, et
         * `allerAuBlocant()` renonçait **en silence** — le même défaut que la décision #148, à
         * un autre endroit. L'identifiant est posé ici, et non dans les deux écrans : un
         * `field.type ===` dans un écran est précisément ce que `PariteRenduQuestionnaireTest`
         * interdit, et il a eu raison de le refuser.
         *
         * Même convention que les champs ordinaires (`idPrefix + field.id`), pour que l'ancre
         * d'un bloc se construise comme toutes les autres.
         */
        return <div id={domId}>{rendreRepeatable(field)}</div>;
    }

    if (field.type === 'textarea') {
        // `apercuListe` : ce champ deviendra une **liste à puces** dans l'acte. Montrer le
        // découpage pendant la frappe plutôt que de l'expliquer — c'est la seule façon pour
        // le clerc de voir qu'une virgule ne sépare pas (voir lib/objetSocial.js).
        const activites = field.apercuListe ? decouperActivites(value || '') : [];

        return (
            <>
                <textarea
                    id={domId}
                    rows={field.apercuListe ? 4 : 3}
                    placeholder={field.placeholder}
                    value={value || ''}
                    disabled={disabled}
                    onChange={(e) => changer(e.target.value)}
                    className="w-full resize-none rounded-lg border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-seal"
                />
                {field.apercuListe && activites.length > 0 && (
                    <div className="mt-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-slate-400">
                            Dans l'acte {activites.length > 1 ? `— ${activites.length} activités` : '— 1 activité'}
                        </p>
                        <ul className="mt-1 space-y-0.5">
                            {activites.map((activite, i) => (
                                <li key={i} className="flex gap-1.5 text-xs text-slate-600">
                                    <span className="text-slate-400">✓</span>
                                    <span>{activite} ;</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </>
        );
    }

    if (field.type === 'select') {
        // Options figées, ou liste calculée par l'écran (`optionsDe`) — les gérants que le
        // registre dit en fonction, par exemple.
        const choix = field.optionsDe
            ? (optionsDynamiques[field.optionsDe] ?? []).map(o => (typeof o === 'string' ? { valeur: o, label: o } : o))
            : (field.options ?? []).map(o => ({ valeur: o, label: o }));

        // ⚠️ **Une liste vide retombe en saisie libre.** `soc.gerant_actuel` est aussi rendu
        // par le formulaire public, où aucune société n'est rattachée : un `<select>` sans
        // option y aurait été un champ que le client voit sans pouvoir le remplir. Même cas
        // pour une société dont le registre ignore le dirigeant.
        if (field.optionsDe && choix.length === 0) {
            return (
                <Input
                    id={domId}
                    type="text"
                    value={value || ''}
                    disabled={disabled}
                    onChange={(e) => changer(e.target.value)}
                    placeholder={field.placeholder ?? ''}
                />
            );
        }

        return (
            <select
                id={domId}
                value={value || ''}
                disabled={disabled}
                onChange={(e) => changer(e.target.value)}
                className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-seal"
            >
                <option value="">— Choisir —</option>
                {choix.map(opt => <option key={opt.valeur} value={opt.valeur}>{opt.label}</option>)}
                {/* Une valeur héritée d'un dossier antérieur, ou calculée autrement que par la
                    table des mandats, peut ne plus figurer dans la liste. L'offrir évite de
                    l'effacer en silence à la première ouverture. */}
                {value && !choix.some(o => o.valeur === value) && (
                    <option value={value}>{value}</option>
                )}
            </select>
        );
    }

    if (field.type === 'date') {
        return (
            <DateField
                id={domId}
                value={value || ''}
                onValueChange={changer}
                disabled={disabled}
            />
        );
    }

    // Heure (2026-11-16, retour R02) : `HH:MM`, saisie par le sélecteur natif. Une ancienne valeur
    // libre (« 10H ») est **lue** sous sa forme canonique : affichée vide, elle aurait été effacée
    // au premier enregistrement. Illisible, elle reste visible en clair sous le champ plutôt que
    // de disparaître.
    if (field.type === 'time') {
        const canonique = normaliserHeure(value);
        return (
            <div>
                <Input
                    id={domId}
                    type="time"
                    value={canonique ?? ''}
                    onChange={(e) => changer(e.target.value)}
                    disabled={disabled}
                    className="w-36 font-ref"
                />
                {value && !canonique && (
                    <p className="mt-1 text-xs text-amber-700">Valeur saisie auparavant : « {value} » — à ressaisir.</p>
                )}
            </div>
        );
    }

    if (field.type === 'number') {
        return (
            <NumberField
                id={domId}
                decimals={field.decimals ?? 0}
                placeholder={field.placeholder}
                value={value || ''}
                onValueChange={changer}
                className={cn(field.mono && 'font-ref', field.readonly && 'bg-slate-50 text-slate-500')}
                disabled={disabled || !!field.readonly}
            />
        );
    }

    if (field.type === 'year') {
        return (
            <Input
                id={domId}
                type="text"
                inputMode="numeric"
                maxLength={4}
                placeholder={field.placeholder}
                value={value || ''}
                disabled={disabled}
                onChange={(e) => changer(e.target.value.replace(/[^0-9]/g, '').slice(0, 4))}
                className="font-ref"
            />
        );
    }

    if (field.type === 'tel') {
        return (
            <PhoneField
                id={domId}
                placeholder={field.placeholder}
                value={value || ''}
                onValueChange={changer}
                disabled={disabled}
            />
        );
    }

    // ── Constante de fait (le pays de résidence) ─────────────────────────────
    // Verrouillée pour ne pas être modifiée par inadvertance, mais **déverrouillable** : un client
    // peut résider à l'étranger. C'est le comportement qui manquait à l'assistant de création,
    // lequel rendait un champ de saisie ordinaire.
    if (field.readonly) {
        return (
            <ChampVerrouille
                id={domId}
                value={value || ''}
                onChange={changer}
                placeholder={field.placeholder}
                className={cn(field.mono && 'font-ref')}
                disabled={disabled}
            />
        );
    }

    return (
        <>
            <Input
                id={domId}
                type={field.type === 'email' ? 'email' : 'text'}
                placeholder={field.placeholder}
                value={value || ''}
                disabled={disabled}
                onChange={(e) => changer(e.target.value)}
                className={cn(field.mono && 'font-ref')}
                list={field.datalist ? `${domId}-list` : undefined}
            />
            {field.datalist && (
                <datalist id={`${domId}-list`}>
                    {field.datalist.map(opt => <option key={opt} value={opt} />)}
                </datalist>
            )}
        </>
    );
}

/**
 * La valeur que ce champ remplace — « actuel : FAYA DISTRIBUTION SARLU ».
 *
 * Addendum v1.2 § 6.2 : « le formulaire affiche, pour chaque opération, la valeur actuelle
 * (en lecture seule) **à côté** de la nouvelle valeur à saisir ». Rien ne le faisait : pour
 * savoir ce qu'il remplaçait, le clerc devait remonter à la carte « Société concernée » — et
 * une note du questionnaire l'y renvoyait explicitement, ce qui disait bien le problème.
 *
 * Déclaré par `compareA: 'soc.denomination'` sur le champ, et lu **ici** : les trois moteurs
 * de rendu passent par ce composant, donc aucun ne peut l'oublier.
 *
 * ⚠️ Silencieux quand la valeur actuelle est vide — une société hors registre, ou une donnée
 * que la fiche ne porte pas. Afficher « actuel : — » occuperait la place sans rien apprendre.
 */
function ValeurActuelle({ field, valeurs }) {
    if (!field.compareA) return null;

    const actuelle = valeurs?.[field.compareA];

    if (actuelle === null || actuelle === undefined || String(actuelle).trim() === '') return null;

    return (
        <p className="text-xs text-slate-500">
            <span className="text-slate-400">actuel : </span>
            <span className="font-medium text-slate-600">{String(actuelle)}</span>
        </p>
    );
}

/**
 * « sur 100 parts (80 %) » sous un nombre qui est une part d'un total — déclaré par
 * `surTotal: 'soc.nombre_parts'` (retour R03, 2026-11-16 : « Parts présentes ou représentées à
 * revoir » — le chiffre seul ne disait pas s'il s'agissait de parts ou d'un pourcentage).
 *
 * Silencieux sans total connu. Le dépassement n'est pas signalé ici mais par `PLAFONDS`, qui le
 * bloque des deux côtés.
 */
function PartDuTotal({ field, valeurs }) {
    if (!field.surTotal) return null;

    const lire = (v) => {
        const n = Number(String(v ?? '').replace(/[\s  ]/g, '').replace(',', '.'));
        return v === '' || v === null || v === undefined || !Number.isFinite(n) ? null : n;
    };
    const total = lire(valeurs?.[field.surTotal]);
    if (!total) return null;

    const valeur = lire(valeurs?.[field.id]);
    const pourcentage = valeur === null ? null : Math.round((valeur / total) * 1000) / 10;

    return (
        <p className="text-xs text-slate-500">
            sur <span className="font-medium text-slate-600">{total.toLocaleString('fr-FR')}</span> {field.unite ?? 'part'}s
            {pourcentage !== null && <span className="text-slate-400"> ({pourcentage.toLocaleString('fr-FR')} %)</span>}
        </p>
    );
}

/**
 * « 1 500 000 GNF la part, 3 fois la valeur nominale » sous un nombre de parts créées ou
 * annulées — déclaré par `prixUnitaire: { montant, reference }`.
 *
 * ⚠️ **Il informe, il ne tranche pas.** Une émission au-dessus du pair est légitime (prime
 * d'émission) ; le questionnaire ne peut donc pas imposer le quotient. Mais rien ne disait à
 * quel prix la part était réellement émise : mesuré le 2026-12-03, **3 des 5 augmentations du
 * registre ne tombent pas au pair**, sans qu'aucun écran ne le signale.
 *
 * Trois états, et le troisième n'est pas une prime :
 *   - au pair — le cas courant, dit en un mot pour que son absence se remarque ;
 *   - au-dessus du pair — une prime d'émission, nommée comme telle ;
 *   - **en dessous du pair** — une part ne s'émet pas sous sa valeur nominale : c'est une
 *     incohérence, et le ton le dit. Mesuré : un dossier du registre est dans ce cas
 *     (5 000 000 pour 100 parts de 300 000).
 */
function PrixUnitaire({ field, valeurs }) {
    if (!field.prixUnitaire) return null;

    const lire = (v) => {
        const n = Number(String(v ?? '').replace(/[\s  ]/g, '').replace(',', '.'));
        return v === '' || v === null || v === undefined || !Number.isFinite(n) ? null : n;
    };

    const montant   = lire(valeurs?.[field.prixUnitaire.montant]);
    const nominale  = lire(valeurs?.[field.prixUnitaire.reference]);
    const parts     = lire(valeurs?.[field.id]);

    if (!montant || !parts || !nominale) return null;

    const unitaire = montant / parts;
    const montantFr = (n) => n.toLocaleString('fr-FR', { maximumFractionDigits: 2 });
    const ecart = unitaire / nominale;
    const la = field.unite === 'action' ? "l'action" : 'la part';

    if (Math.abs(unitaire - nominale) < 0.5) {
        return <p className="text-xs text-slate-500">au pair : {montantFr(nominale)} GNF {la}</p>;
    }

    if (unitaire < nominale) {
        return (
            <p className="text-xs text-warning-text">
                {montantFr(unitaire)} GNF {la}, <span className="font-medium">en dessous de la
                valeur nominale</span> ({montantFr(nominale)}) — une {field.unite ?? 'part'} ne s{"'"}émet pas sous sa
                valeur nominale.
            </p>
        );
    }

    return (
        <p className="text-xs text-slate-500">
            {montantFr(unitaire)} GNF {la}, soit {montantFr(ecart)} fois la valeur nominale
            <span className="text-slate-400"> (prime d{"'"}émission)</span>
        </p>
    );
}

/**
 * Mise en garde **non bloquante**, déclarée sur le champ : `avertir: { si, message }` (2026-11-16,
 * quorum non atteint). Affichée quand la valeur vaut `si` — pour une case, « décochée » couvre
 * aussi le champ jamais renseigné. Elle n'entre pas dans les blocages : elle informe, elle
 * n'empêche pas d'avancer.
 */
function Avertissement({ field, value, className }) {
    if (!field.avertir) return null;

    const actuelle = field.type === 'checkbox' ? !!value : value;
    // Une valeur, ou plusieurs qui appellent la même mise en garde.
    if (![field.avertir.si].flat().includes(actuelle)) return null;

    return (
        <p className={cn('flex items-start gap-1 text-xs text-amber-700', className)}>
            <AlertCircle className="mt-0.5 h-3 w-3 shrink-0" />
            {field.avertir.message}
        </p>
    );
}

function Note({ field, className }) {
    if (!field.note) return null;

    return (
        <p className={cn('flex items-center gap-1 text-xs text-warning-text', className)}>
            <AlertCircle className="h-3 w-3 shrink-0" />
            {field.note}
        </p>
    );
}

function Motif({ motif, className }) {
    if (!motif) return null;

    return (
        <p className={cn('flex items-center gap-1 text-xs text-danger', className)}>
            <AlertCircle className="h-3 w-3 shrink-0" />
            {motif}
        </p>
    );
}

/**
 * Classes de mise en page d'un champ — largeur, retrait d'un champ conditionnel, bordure rouge.
 *
 * Séparées du champ lui-même parce que la grille appartient à l'écran : l'assistant et le modal
 * rangent en deux colonnes, l'intake en une seule sur mobile.
 */
export function classesChamp({ field, enDefaut = false }) {
    const pleineLargeur = field.type === 'checkbox'
        || field.type === 'checkbox_required'
        || field.type === 'textarea'
        || field.type === 'repeatable'
        || field.type === 'checkbox_group';

    return cn(
        pleineLargeur && 'sm:col-span-2',
        field.showIf && 'border-l-2 border-seal/30 pl-3',
        // Cible les contrôles descendants plutôt que d'ajouter une prop à chacun des types rendus.
        enDefaut && '[&_input]:border-danger [&_textarea]:border-danger [&_select]:border-danger [&_input]:ring-1 [&_input]:ring-danger/20',
    );
}
