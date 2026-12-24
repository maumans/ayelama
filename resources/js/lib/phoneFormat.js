// Formatage des numéros de téléphone guinéens : groupes 3-2-2-2 (ex. "621 45 67 43").
// La valeur affichée EST la valeur stockée, contrairement aux champs numériques.
//
// Un numéro **international** (`+223…`, `00223…`) est gardé tel que tapé : jusqu'au 2026-12-24 il
// était ramené à neuf chiffres en silence, « +223 20 22 33 44 » devenant « 223 20 22 33 » — un
// numéro faux pour toute société mère étrangère. L'indicatif ayant un à trois chiffres, on ne
// devine pas le groupement. Vingt caractères : la borne de `parties.*.telephone`.

export function formatPhoneDisplay(raw) {
    const texte = String(raw ?? '').trimStart();
    if (/^(\+|00)/.test(texte)) {
        const plus = texte.startsWith('+') ? '+' : '';
        return (plus + texte.replace(/[^\d ]/g, '').replace(/ {2,}/g, ' ').trimStart()).slice(0, 20);
    }

    const digits = String(raw ?? '').replace(/\D/g, '').slice(0, 9);
    return [digits.slice(0, 3), digits.slice(3, 5), digits.slice(5, 7), digits.slice(7, 9)]
        .filter(Boolean)
        .join(' ');
}
