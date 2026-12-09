<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Compter les pages des actes
    |--------------------------------------------------------------------------
    |
    | Les timbres fiscaux et les rôles se facturent **à la page** : la quantité
    | est le nombre de pages des actes soumis au timbre. Ce nombre ne peut pas
    | se lire dans le `.docx` produit — mesuré le 2026-12-08, la propriété
    | `docProps/app.xml` y est recopiée du gabarit, jamais recalculée : l'acte
    | rempli de SOC-2026-0005 annonçait les chiffres exacts de son modèle, au
    | caractère près. On convertit donc en PDF, où les pages sont un fait.
    |
    | `binaire` : la commande de conversion. ⚠️ **`LIBREOFFICE_BIN` et non un nom
    | nouveau** : la variable était déjà déclarée dans `.env.example` et dans le
    | `.env` du projet, en prévision de cette conversion, mais lue nulle part. En
    | introduire une seconde aurait fait deux réglages pour une même chose, dont
    | un silencieusement ignoré.
    |
    | Laissée vide, le comptage est simplement **absent** — la quantité reste
    | saisie à la main, comme avant, plutôt que devinée.
    |
    */

    'conversion_pdf' => [
        'binaire'  => env('LIBREOFFICE_BIN', 'libreoffice'),
        // Une conversion qui s'éternise ne doit pas retenir l'entrée en Édition.
        'timeout'  => (int) env('LIBREOFFICE_TIMEOUT', 120),
    ],

];
