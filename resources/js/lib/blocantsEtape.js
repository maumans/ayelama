// Ce qui empêche de passer à l'étape suivante de l'assistant de création — **énuméré**, pas résumé
// en un booléen.
//
// L'ancien `canNext()` de Create.jsx agrégeait quatre familles de blocages hétérogènes en un seul
// `&&` et n'en restituait aucune : le bouton « Suivant » se grisait sans qu'on puisse savoir lequel
// des trente champs d'un questionnaire de modification, réparti sur dix sections, était en cause.
//
// Même retournement que `getStepBlockers()` a opéré pour le workflow du dossier, dont le panneau
// « conditions requises » énumère déjà ce qui bloque l'avancement. L'assistant parle donc le même
// langage que la fiche.

import { groupFieldsBySection, roleRepresentant } from '@/lib/partiesPayload';
import { CONTRAINTES_DATES, EFFECTIFS, PAIRES_DATES, PLAFONDS, PLANCHERS, SOMMES, getVisibleFields, roleGeo } from '@/data/questionnaires';
import { estChampIdentite, identiteMasquee, personneDuChamp, representantLibreDeLigne } from '@/lib/clientFields';
import { anomaliesSuccession } from '@/lib/successionVente';
import { incoherenceOrdre, incoherencePassee, incoherencesTriplet } from '@/lib/coherenceDates';

export const OBJET_LONGUEUR_MIN = 10;

/**
 * Une vente oppose deux parties : deviner le client prenait toujours l'acquéreur.
 * Miroir de `StoreDossierRequest::demandeLeClient()`, qui tranche.
 */
export function clientDuDossierRequis(categorie) {
    return (categorie?.id ?? categorie) === 'vente';
}

/**
 * Un champ requis est-il satisfait ?
 *
 * ⚠️ Un tableau vide est *truthy* en JavaScript : sans ce cas, un `checkbox_group` obligatoire dont
 * aucune case n'est cochée passerait pour rempli.
 */
function estRempli(valeur) {
    if (Array.isArray(valeur)) return valeur.length > 0;
    if (typeof valeur === 'string') return valeur.trim().length > 0;
    return valeur !== null && valeur !== undefined && valeur !== false && valeur !== '';
}

/**
 * Raison rédigée pour un champ requis vide — le type du champ dit ce qu'on attend.
 *
 * `nbOptionsGeo` distingue les deux situations d'un champ de lieu, que « Choisissez une valeur »
 * confondait : *aucune option n'existe* et *aucune n'a été choisie*. Le premier cas est majoritaire
 * — 33 des 39 communes n'ont aucun quartier au référentiel — et le message renvoyait alors l'étude
 * vers une liste vide, sans dire que le recours (ajouter le lieu) était juste en dessous.
 */
function raisonChampVide(field, nbOptionsGeo = undefined) {
    // Raison rédigée par le champ lui-même, quand le générique dirait moins que la conséquence.
    // « Champ obligatoire » ne dit pas *pourquoi* la date d'une procuration l'est — l'acte la
    // vise « en date du… ». Mécanisme général plutôt qu'un `if` par champ : le schéma est le
    // seul endroit qui sait ce que le champ signifie.
    if (field.raisonSiVide) return field.raisonSiVide;

    const geo = roleGeo(field.id);

    if (geo) {
        if (nbOptionsGeo === null) {
            return geo.niveau === 'commune'
                ? "Choisissez d'abord la ville"
                : "Choisissez d'abord la commune";
        }

        if (nbOptionsGeo === 0) {
            return `Aucun${geo.niveau === 'commune' ? 'e' : ''} ${geo.niveau} au référentiel — ajoutez-${geo.niveau === 'commune' ? 'la' : 'le'} depuis le champ`;
        }
    }

    switch (field.type) {
        case 'checkbox_group':    return 'Cochez au moins une option';
        case 'checkbox_required': return 'Cette confirmation est obligatoire';
        case 'select':            return 'Choisissez une valeur';
        case 'date':              return 'Renseignez une date';
        case 'time':              return 'Renseignez une heure';
        default:                  return 'Champ obligatoire';
    }
}

/**
 * Incohérences du questionnaire : ce qui est saisi mais ne tient pas debout.
 *
 * Trois familles, toutes **déclarées en PHP et recopiées en JS**, l'égalité étant verrouillée par
 * `CoherenceDonneesTest` : les dates (`PAIRES_DATES`, `CONTRAINTES_DATES`), les plafonds
 * (`PLAFONDS`) et les sommes de blocs répétables (`SOMMES`).
 *
 * ⚠️ La fonction s'appelait `blocantsDates` ; elle ne portait déjà plus que des dates depuis les
 * plafonds du 2026-11-16, et les sommes du 2026-12-02 ont achevé de rendre le nom faux.
 *
 * Ne portent que sur des champs **présents dans le questionnaire courant** : une règle déclarée
 * dont aucun champ n'existe ici ne doit rien produire.
 */
function blocantsCoherence(visibleFields, formValues) {
    const parId = new Map(visibleFields.map(f => [f.id, f]));
    const blocants = [];

    // La section **de la carte qui affiche le champ**, par le même regroupement que le rendu.
    // ⚠️ Corrigé le 2026-11-16 : on lisait `field.section`, que seul le premier champ d'une section
    // porte — « Date de l'assemblée » ou « Parts présentes » se rangeaient sous « Informations
    // générales », et le badge de compte s'allumait sur une autre carte que la leur. C'est l'écueil
    // que la boucle des champs obligatoires, plus bas, évitait déjà.
    const sectionDe = new Map();
    for (const groupe of groupFieldsBySection(visibleFields)) {
        for (const f of groupe.fields) sectionDe.set(f.id, groupe.name || 'Informations générales');
    }

    const ajouter = (champ, message) => {
        const field = parId.get(champ);
        if (!field) return;

        blocants.push({
            cle: champ,
            section: sectionDe.get(champ) ?? 'Informations générales',
            label: field.label,
            raison: message,
            ancre: champ,
        });
    };

    for (const groupe of PAIRES_DATES) {
        const present = [groupe.naissance, groupe.delivree, groupe.expire].some(c => c && parId.has(c));
        if (!present) continue;

        const anomalies = incoherencesTriplet(
            {
                naissance: groupe.naissance ? formValues[groupe.naissance] : null,
                delivree:  groupe.delivree  ? formValues[groupe.delivree]  : null,
                expire:    groupe.expire    ? formValues[groupe.expire]    : null,
            },
            groupe,
        );

        for (const { champ, message } of anomalies) ajouter(champ, message);
    }

    for (const contrainte of CONTRAINTES_DATES) {
        if (!parId.has(contrainte.champ)) continue;

        const anomalie = contrainte.genre === 'passee'
            ? incoherencePassee(formValues[contrainte.champ], contrainte.message)
            : incoherenceOrdre(formValues[contrainte.apres], formValues[contrainte.champ], contrainte.message);

        if (anomalie) ajouter(contrainte.champ, anomalie);
    }

    // Plafonds numériques (2026-11-16, retour R03) — miroir de CoherenceDonneesService::PLAFONDS.
    for (const { champ, plafond, message } of PLAFONDS) {
        if (!parId.has(champ)) continue;
        const valeur = nombre(formValues[champ]);
        const max = nombre(formValues[plafond]);
        if (valeur !== null && max !== null && valeur > max) ajouter(champ, message);
    }

    // Planchers (2026-12-11, SA : libéré du quart au moins) — miroir de CoherenceDonneesService::PLANCHERS.
    for (const { champ, base, fraction, message } of PLANCHERS) {
        if (!parId.has(champ)) continue;
        const valeur = nombre(formValues[champ]);
        const reference = nombre(formValues[base]);
        if (valeur !== null && reference !== null && valeur < reference * fraction - 0.0001) ajouter(champ, message);
    }

    /*
     * Sommes qui doivent tomber juste — miroir de `CoherenceDonneesService::SOMMES`.
     *
     * Le cas que l'étude a signalé le 2026-12-02 : deux associés à 100 parts chacun pour un
     * capital divisé en 100 parts. Le serveur le refusait déjà en 422 depuis ce jour, mais un
     * refus qu'on découvre en cliquant « Enregistrer » n'aide personne — c'est exactement ce
     * que `blocantsEtape` existe pour éviter.
     *
     * ⚠️ Le blocant est posé sur le **bloc**, pas sur une ligne : l'écart appartient au total,
     * et désigner une ligne au hasard ferait corriger la mauvaise.
     */
    for (const { bloc, champ, total, message } of SOMMES) {
        const field = parId.get(bloc);
        if (!field) continue;

        const somme = sommeDuBloc(formValues[bloc], champ);
        const attendu = typeof total === 'string'
            ? nombre(formValues[total])
            : sommeDuBloc(formValues[total.bloc], total.champ);

        // Les deux termes, sinon rien : une saisie en cours n'est pas une erreur.
        if (somme === null || attendu === null || Math.abs(somme - attendu) < 0.0001) continue;

        blocants.push({
            cle: bloc,
            section: sectionDe.get(bloc) ?? 'Informations générales',
            label: field.label,
            // Les deux nombres : « ça ne tombe pas juste » sans dire de combien oblige à tout
            // recompter à la main.
            raison: `${message.replace(/\.$/, '')} (${lisible(somme)} au lieu de ${lisible(attendu)})`,
            ancre: bloc,
        });
    }

    /*
     * Effectifs plafonnés — miroir de `CoherenceDonneesService::EFFECTIFS`. Deux lignes
     * « Président » donneraient des statuts nommant deux présidents.
     */
    for (const { bloc, champ, valeur, max, message } of EFFECTIFS) {
        const field = parId.get(bloc);
        if (!field) continue;

        const nb = effectifDuBloc(formValues[bloc], champ, valeur);
        if (nb <= max) continue;

        blocants.push({
            cle: bloc,
            section: sectionDe.get(bloc) ?? 'Informations générales',
            label: field.label,
            raison: `${message.replace(/\.$/, '')} (${nb} lignes « ${valeur} »)`,
            ancre: bloc,
        });
    }

    // Les liens entre les lignes d'une succession : branche, représentant, homonymes.
    for (const { bloc, idx, champ, raison } of anomaliesSuccession(formValues)) {
        const field = parId.get(bloc);
        if (!field) continue;
        const ancre = `${bloc}.${idx}.${champ}`;
        const sous = (field.fields ?? []).find(f => f.id === champ);
        blocants.push({
            cle: ancre, section: sectionDe.get(bloc) ?? 'Informations générales',
            label: `${field.label} ${idx + 1} — ${sous?.label ?? champ}`, raison, ancre,
        });
    }

    return blocants;
}

/** Nombre de lignes d'un bloc dont `champ` vaut `valeur`. */
function effectifDuBloc(lignes, champ, valeur) {
    return Array.isArray(lignes) ? lignes.filter(l => l && l[champ] === valeur).length : 0;
}

/**
 * Le total d'un champ sur les lignes d'un bloc répétable.
 *
 * `null` quand aucune ligne ne le renseigne : zéro dirait « rien n'est réparti », ce qui n'est
 * pas la même chose que « personne n'a encore saisi ». Miroir de
 * `CoherenceDonneesService::sommeDuBloc()`.
 */
function sommeDuBloc(lignes, champ) {
    if (!Array.isArray(lignes)) return null;

    let total = null;

    for (const ligne of lignes) {
        const valeur = nombre(ligne?.[champ]);
        if (valeur !== null) total = (total ?? 0) + valeur;
    }

    return total;
}

/** Un total sans décimale inutile : « 100 » plutôt que « 100,00 ». */
function lisible(valeur) {
    return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 }).format(valeur);
}

/** Un nombre saisi (« 1 000 », « 100 ») ou null — une saisie vide ne se compare à rien. */
function nombre(valeur) {
    if (valeur === null || valeur === undefined || valeur === '') return null;
    const n = Number(String(valeur).replace(/[\s\u202f\u00a0]/g, '').replace(',', '.'));
    return Number.isFinite(n) ? n : null;
}

/**
 * Ancre DOM d'une carte de section — partagée par le rendu et par la liste des blocants, pour
 * qu'un champ **masqué** (porté par une fiche liée) puisse renvoyer vers sa section à défaut de
 * pouvoir renvoyer vers lui-même.
 */
export function ancreSection(nom) {
    if (!nom) return null;
    return 'section-' + nom.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-').replace(/(^-|-$)/g, '');
}

/**
 * Tout ce qui manque à l'étape courante.
 *
 * @param {object}   ctx
 * @param {number}   ctx.step             Étape courante (0 = catégorie, 1 = détails, 2 = récap)
 * @param {?string}  ctx.categorie
 * @param {?object}  ctx.typeActe
 * @param {object[]} ctx.visibleFields    Champs du questionnaire après filtrage par `showIf`
 * @param {object}   ctx.formValues
 * @param {string}   ctx.objet
 * @param {string}   ctx.notaireId
 * @param {object}   [ctx.optionsGeo]     id de champ géo → nombre d'options chargées (`null` si le
 *                                        parent n'est pas encore choisi). Remonté par `LieuSelect`,
 *                                        pour que le blocant ne réponde pas « Choisissez une
 *                                        valeur » devant une liste vide.
 * @param {Function} [ctx.estMasque]      (field, groupe) => bool — le champ est-il retiré de la
 *                                        saisie parce qu'une fiche liée le porte ? Il bloque
 *                                        toujours, mais on ne peut pas y renvoyer : on renvoie
 *                                        alors vers la fiche à compléter.
 * @returns {Array<{cle: string, section: string, label: string, raison: string, ancre: string}>}
 *          Dans l'ordre d'apparition à l'écran — c'est cet ordre qui décide vers quel champ on
 *          défile en premier.
 */
/**
 * Ce qu'il faut dire d'un champ d'identité retiré de la saisie, et vers quelle fiche renvoyer.
 *
 * ⚠️ Deux situations que l'ancien libellé confondait. « Absent de la fiche liée » suppose qu'une
 * fiche est liée — vrai pour un titulaire, dont les champs ne se masquent qu'au rattachement ;
 * **faux pour un représentant** depuis le 2026-12-10, dont le sous-espace est masqué en
 * permanence parce qu'il se désigne au lieu de se taper (voir `identiteMasquee`). Sans cette
 * distinction, l'étude lisait « à compléter sur la fiche liée » pour un mandataire qu'elle
 * n'avait encore choisi nulle part.
 *
 * Et le renvoi suivait le même raccourci : `groupe.clientRole` ouvre la fiche du **représenté**.
 * Pour un champ `repr_*`, c'est celle du représentant qu'il faut ouvrir.
 */
function indicationChampMasque(fieldId, clientRole) {
    const estRepresentant = personneDuChamp(fieldId) === 'representant';

    return {
        raison: estRepresentant
            ? 'Le représentant se désigne par sa fiche — choisissez-la, ou complétez-la'
            : 'Absent de la fiche liée — à compléter sur la fiche',
        roleClient: estRepresentant ? (roleRepresentant(clientRole) ?? clientRole ?? null) : (clientRole ?? null),
    };
}

export function blocantsEtape({ step, categorie, typeActe, visibleFields = [], formValues = {}, objet = '', notaireId = '', reviseurId = '', clientPrincipal = null, estMasque = null, optionsGeo = {} }) {
    if (step === 0) {
        // L'étape « catégorie » souffrait du même défaut, en moins visible : « Suivant » y était
        // grisé sans rien dire non plus.
        return categorie
            ? []
            : [{ cle: 'categorie', section: "Type d'acte", label: "Catégorie d'acte", raison: 'Choisissez une catégorie', ancre: null }];
    }

    if (step !== 1) return [];

    const blocants = [];

    if (!typeActe) {
        return [{ cle: 'type_acte', section: "Type d'acte", label: "Type d'acte", raison: 'Choisissez la procédure', ancre: null }];
    }

    // ── Champs du questionnaire, dans leur ordre d'affichage ─────────────────
    //
    // Passage par `groupFieldsBySection` et non par une boucle sur `visibleFields` : dans
    // `questionnaires.js`, **seul le premier champ d'une section porte `section`**, les suivants
    // l'héritent. Lire `field.section` directement rangerait la quasi-totalité des champs sous une
    // section fantôme — et les badges des cartes, qui se calent sur `group.name`, ne
    // correspondraient à rien. Une seule implémentation du regroupement, donc aucune divergence
    // possible avec le rendu.
    for (const groupe of groupFieldsBySection(visibleFields)) {
        const section = groupe.name || 'Informations générales';

        for (const field of groupe.fields) {
            if (field.type === 'repeatable') {
                const min = field.min ?? 1;
                const items = formValues[field.id] ?? [];
                const nb = items.length;

                if (nb < min) {
                    blocants.push({
                        cle: field.id,
                        section,
                        label: field.label,
                        raison: nb === 0
                            ? `Ajoutez au moins ${min === 1 ? '1 entrée' : `${min} entrées`}`
                            : `Au moins ${min} entrées — ${nb} saisie${nb > 1 ? 's' : ''}`,
                        ancre: field.id,
                    });
                }

                /*
                 * Une fonction que le bloc **exige** (`exige`) — le Président d'une SAS. Comme un
                 * champ obligatoire, c'est une obligation de saisie : elle vit dans le schéma et
                 * se vérifie ici seulement (décision #33). Posée sur le bloc, pas sur une ligne :
                 * c'est une ligne qui **manque**.
                 */
                for (const { champ, valeur, message } of field.exige ?? []) {
                    if (nb > 0 && effectifDuBloc(items, champ, valeur) === 0) {
                        blocants.push({ cle: field.id, section, label: field.label, raison: message, ancre: field.id });
                    }
                }

                // L'inverse : une réponse que peu de lignes peuvent porter (l'administrateur d'une
                // succession). `EFFECTIFS` ne lit que du texte ; ici c'est une case.
                for (const { champ, valeur, max, message } of field.auPlus ?? []) {
                    if (effectifDuBloc(items, champ, valeur) > max) {
                        blocants.push({ cle: field.id, section, label: field.label, raison: message, ancre: field.id });
                    }
                }

                /*
                 * `uneSeuleSi` : une réponse du questionnaire peut n'admettre qu'une ligne — l'associé
                 * **unique** d'une société mère (succursale, 2026-12-24). La forme décide des accords du
                 * PV : deux comparants sous « L'actionnaire unique a pris » serait un acte faux.
                 */
                if (nb > 1 && (field.uneSeuleSi ?? []).some(c => c.parmi.includes(formValues[c.champ]))) {
                    blocants.push({ cle: field.id, section, label: field.label, raison: 'Une seule personne : cette société a un associé unique', ancre: field.id });
                }

                /*
                 * Les champs obligatoires **à l'intérieur** des lignes.
                 *
                 * Ce contrôle n'existait pas : seul le *nombre* de lignes était vérifié, et les
                 * 72 champs `required` déclarés dans les 13 blocs répétables des 12
                 * questionnaires ne bloquaient rien. L'étude a buté dessus le 2026-11-27, sur une
                 * constitution de SARL : la case « se fait représenter » cochée sur le troisième
                 * associé, le nom du mandataire saisi, mais « À quel titre » laissé vide. Rien ne
                 * s'allumait, « Créer » restait actif, et la soumission revenait en 422 avec la
                 * phrase brute de Laravel — « The parties.2.representation_motif field is required
                 * when parties.2.represente_par_cle is present ». Le seul champ dont l'oubli parle,
                 * parce que `StoreDossierRequest` porte un `required_with` dessus ; les 62 autres
                 * partaient simplement à NULL, sans un mot.
                 *
                 * L'astérisque rouge était pourtant déjà à l'écran, posée par `RepeatableGroup` :
                 * c'est l'énumération qui manquait, pas la déclaration.
                 *
                 * `getVisibleFields(field.fields, item)` et non `field.fields` : dans une ligne,
                 * les clés sont **à plat** (`repr_titre_date`) et les `showIf` s'évaluent contre
                 * l'item — exactement ce que fait `champsAffichables()` dans `RepeatableGroup`.
                 * Réclamer la forme d'un titre de procuration à qui n'a coché aucune
                 * représentation serait pire que le silence d'avant.
                 */
                for (const [idx, item] of items.entries()) {
                    const fiches = {
                        partie: item?.client ?? null,
                        representant: item?.representant_client ?? null,
                        representantLibre: representantLibreDeLigne(item),
                    };

                    for (const sous of getVisibleFields(field.fields ?? [], item ?? {})) {
                        if (!sous.required || estRempli(item?.[sous.id])) continue;

                        // Même masquage qu'à l'écran : une fiche rattachée retire les champs
                        // d'identité de **sa** personne (la ligne ou son représentant, pas les
                        // deux). Le champ bloque toujours — mais on ne peut pas y renvoyer, il
                        // n'est plus affiché : on renvoie alors vers la carte, comme pour une
                        // section scalaire.
                        const masque = identiteMasquee(sous.id, fiches);
                        const ancre = `${field.id}.${idx}.${sous.id}`;
                        const indication = masque ? indicationChampMasque(sous.id, field.clientRole) : null;

                        blocants.push({
                            cle: ancre,
                            section,
                            label: `${field.label} ${idx + 1} — ${sous.label}`,
                            raison: indication ? indication.raison : raisonChampVide(sous),
                            ancre: masque ? ancreSection(groupe.name) : ancre,
                            roleClient: indication ? indication.roleClient : null,
                        });
                    }
                }

                continue;
            }

            if (field.required && !estRempli(formValues[field.id])) {
                // Champ retiré de la saisie parce qu'une fiche liée (client ou société) le porte :
                // il bloque toujours, mais aucun contrôle ne l'affiche. C'était le blocage
                // silencieux par excellence — le bouton se grisait sans qu'aucun champ visible ne
                // soit en défaut. On dit alors quoi faire, et on renvoie vers la fiche.
                const masque = estMasque ? estMasque(field, groupe) : false;

                blocants.push({
                    cle: field.id,
                    section,
                    label: field.label,
                    raison: masque
                        ? indicationChampMasque(field.id, groupe.clientRole).raison
                        : raisonChampVide(field, optionsGeo[field.id]),
                    ancre: masque ? ancreSection(groupe.name) : field.id,
                    /*
                     * Rôle de la fiche qui porte ce champ, quand il est masqué.
                     *
                     * ⚠️ Sans lui, la seule action possible était de défiler jusqu'à la carte de la
                     * section — or le champ n'y est pas : il vit **dans la modale de la fiche
                     * client**. L'étude devait deviner qu'il fallait ouvrir la fiche, puis y trouver
                     * le champ. Le panneau peut désormais ouvrir la bonne fiche directement.
                     */
                    roleClient: masque ? indicationChampMasque(field.id, groupe.clientRole).roleClient : null,
                });
            }
        }
    }

    // ── Cohérence des dates ──────────────────────────────────────────────────
    // Distincte des champs requis : ici la valeur **est** saisie, mais décrit une situation
    // impossible. Ces contrôles n'existaient que sur la fiche client, et aucun des 25 champs de date
    // des questionnaires n'était vérifié — ni ici, ni côté serveur.
    blocants.push(...blocantsCoherence(visibleFields, formValues));

    // ── Informations générales du dossier ────────────────────────────────────
    const objetSaisi = (objet ?? '').trim();

    if (objetSaisi.length < OBJET_LONGUEUR_MIN) {
        blocants.push({
            cle: 'objet',
            section: 'Dossier',
            label: 'Objet du dossier',
            // Règle jusqu'ici invisible : le placeholder qui l'énonce disparaît à la première frappe.
            raison: objetSaisi.length === 0
                ? `Champ obligatoire — ${OBJET_LONGUEUR_MIN} caractères minimum`
                : `${OBJET_LONGUEUR_MIN} caractères minimum — ${objetSaisi.length} saisi${objetSaisi.length > 1 ? 's' : ''}`,
            ancre: 'objet',
        });
    }

    if (!notaireId) {
        blocants.push({
            cle: 'notaire_id',
            section: 'Intervenants',
            label: 'Notaire en charge',
            raison: 'Choisissez le notaire en charge',
            ancre: 'notaire_id',
        });
    }

    // Exigé par le serveur dès la création (StoreDossierRequest) : il ne se découvrait qu'en voulant
    // quitter l'Initialisation.
    if (!reviseurId) {
        blocants.push({
            cle: 'reviseur_id',
            section: 'Intervenants',
            label: 'Certificateur',
            raison: 'Choisissez le certificateur',
            ancre: 'reviseur_id',
        });
    }

    if (clientDuDossierRequis(categorie) && !clientPrincipal) {
        blocants.push({
            cle: 'client_principal_id',
            section: 'Dossier',
            label: 'Client du dossier',
            raison: "Indiquez qui est le client de l'étude : le vendeur, l'acquéreur ou un tiers",
            ancre: 'client_principal_id',
        });
    }

    return blocants;
}

/**
 * Blocants regroupés par section, dans l'ordre d'apparition — forme attendue par le panneau.
 *
 * @returns {Array<{section: string, lignes: object[]}>}
 */
export function blocantsParSection(blocants) {
    const groupes = [];

    for (const blocant of blocants) {
        const dernier = groupes.find(g => g.section === blocant.section);
        if (dernier) dernier.lignes.push(blocant);
        else groupes.push({ section: blocant.section, lignes: [blocant] });
    }

    return groupes;
}

/**
 * Nombre de blocants par nom de section — alimente les badges des en-têtes de cartes.
 *
 * @returns {Record<string, number>}
 */
export function compterParSection(blocants) {
    return blocants.reduce((acc, b) => ({ ...acc, [b.section]: (acc[b.section] ?? 0) + 1 }), {});
}

/** Clés des champs en défaut — pour l'état d'erreur des champs après une tentative de validation. */
export function clesEnDefaut(blocants) {
    return new Set(blocants.map(b => b.cle));
}

/**
 * Champ → motif rédigé, pour afficher la raison **sous le champ concerné**.
 *
 * Une `Map` plutôt qu'un `Set` doublé d'un `find` dans la liste : le rendu interroge un champ à la
 * fois, et le premier blocant d'un champ est celui qu'on montre.
 *
 * @returns {Map<string, string>}
 */
export function motifsParChamp(blocants) {
    const motifs = new Map();

    for (const blocant of blocants) {
        if (!motifs.has(blocant.cle)) motifs.set(blocant.cle, blocant.raison);
    }

    return motifs;
}

/**
 * Fait défiler jusqu'au champ concerné et lui donne le focus quand c'est possible.
 *
 * Les champs portent déjà un `id` égal à leur identifiant de questionnaire : l'ancre existe, rien à
 * inventer. `block: 'center'` plutôt que `'start'` — un champ collé sous l'en-tête collant serait à
 * moitié masqué.
 */
export function allerAuBlocant(ancre) {
    if (!ancre) return;

    const cible = document.getElementById(ancre);
    if (!cible) return;

    cible.scrollIntoView({ behavior: 'smooth', block: 'center' });

    /*
     * Halo temporaire sur le champ atteint.
     *
     * Défiler ne suffit pas à dire *où* l'on a atterri : sur une carte de dix champs, l'œil doit
     * encore chercher. Le halo dure le temps d'être vu puis s'effface, sans laisser d'état à gérer.
     * La classe est portée par l'enveloppe du champ quand elle existe — c'est elle qui a la taille
     * du bloc, libellé compris — sinon par le contrôle lui-même.
     */
    const halo = cible.closest('[data-champ]') ?? cible;
    halo.classList.add('halo-cible');
    window.setTimeout(() => halo.classList.remove('halo-cible'), 1600);

    // Le focus après le défilement : le donner avant ferait sauter la page au lieu de l'animer.
    window.setTimeout(() => {
        if (typeof cible.focus === 'function') cible.focus({ preventScroll: true });
    }, 350);
}
