import React, { useMemo, useState } from "react";
import { ChevronDown, PenSquare } from "lucide-react";
import { Button } from "@/components/ui/button";
import { decrireChampsVides } from "@/lib/champsVides";
import { cn } from "@/lib/utils";

/**
 * « 12 champs vides » à côté d'un acte, et leur liste au clic. Rien quand l'acte est complet.
 * Un avertissement, pas un blocage : certains champs se complètent à la main, et l'étude le sait.
 */
export default function ChampsVides({ champs, typeActeCode, onCompleter }) {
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
