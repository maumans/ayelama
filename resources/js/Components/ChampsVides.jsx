import React, { useMemo, useState } from "react";
import { ChevronDown, Landmark, PenSquare } from "lucide-react";
import { Button } from "@/components/ui/button";
import { champsDuDepot, decrireChampsVides } from "@/lib/champsVides";
import { cn } from "@/lib/utils";

/**
 * « 12 champs vides » à côté d'un acte, et leur liste au clic. Rien quand l'acte est complet.
 * Un avertissement, pas un blocage : certains champs se complètent à la main, et l'étude le sait.
 *
 * Les numéros du dépôt à la Conservation foncière sont dits à part : le questionnaire ne les demande
 * pas. `onDepot` mène à leur encadré ; absent, la saisie n'est pas encore ouverte.
 */
export default function ChampsVides({ champs, typeActeCode, onCompleter, onDepot }) {
    const depot = useMemo(() => champsDuDepot(champs), [champs]);
    return (
        <>
            <ChampsDuQuestionnaire
                champs={depot.length ? champs.filter((c) => !depot.includes(c)) : champs}
                typeActeCode={typeActeCode}
                onCompleter={onCompleter}
            />
            {depot.length > 0 && (onDepot ? (
                <button
                    type="button"
                    onClick={onDepot}
                    className="inline-flex items-center gap-1 rounded-full bg-warning-bg px-2 py-0.5 text-xs font-medium text-warning-text hover:underline"
                >
                    <Landmark className="h-3 w-3" />
                    Compléter le dépôt à la Conservation foncière
                </button>
            ) : (
                <span
                    className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-600"
                    title="Numéro du bordereau, numéro et date du registre des dépôts : ils sont donnés par la Conservation foncière."
                >
                    {depot.length} numéro{depot.length > 1 ? "s" : ""} à compléter à l'étape Formalités
                </span>
            ))}
        </>
    );
}

function ChampsDuQuestionnaire({ champs, typeActeCode, onCompleter }) {
    const [ouvert, setOuvert] = useState(false);
    const groupes = useMemo(
        () => decrireChampsVides(champs, typeActeCode),
        [champs, typeActeCode],
    );
    const total = groupes.reduce((n, g) => n + g.champs.length, 0);

    if (total === 0) return null;

    return (
        <>
            <button
                type="button"
                aria-expanded={ouvert}
                onClick={() => setOuvert((o) => !o)}
                className="inline-flex items-center gap-1 rounded-full bg-warning-bg px-2 py-0.5 text-xs font-medium text-warning-text hover:underline"
            >
                {total} champ{total > 1 ? "s" : ""} vide{total > 1 ? "s" : ""}
                <ChevronDown
                    className={cn("h-3 w-3 transition-transform", ouvert && "rotate-180")}
                />
            </button>
            {ouvert && (
                <div className="mt-1 basis-full rounded-lg border border-amber-200 bg-warning-bg p-3 text-xs text-warning-text">
                    <ul className="space-y-1">
                        {groupes.map(({ groupe, champs: libelles }) => (
                            <li key={groupe}>
                                <span className="font-medium">{groupe} :</span>{" "}
                                {libelles.join(", ")}
                            </li>
                        ))}
                    </ul>
                    {onCompleter && (
                        <Button
                            size="sm"
                            variant="outline"
                            className="mt-2 h-7 gap-1.5"
                            onClick={onCompleter}
                        >
                            <PenSquare className="h-3.5 w-3.5" />
                            Compléter dans le questionnaire
                        </Button>
                    )}
                </div>
            )}
        </>
    );
}
