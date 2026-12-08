<?php

use App\Models\DocumentFichier;
use App\Models\ModeleActe;
use Illuminate\Database\Migrations\Migration;

/**
 * Les insertions au JORG rangées dans leur propre catégorie.
 *
 * Un document recopie à sa génération le `type_document` de son gabarit (ActesGeneratorService).
 * Le gabarit « Insertion au JORG » portait `acte_principal` ; il a reçu `insertion` le
 * 2026-12-02, mais les documents déjà produits gardent l'ancienne valeur — rien ne les relit.
 *
 * Sans conséquence jusqu'au 2026-12-08, où le comptage des pages timbrées est arrivé : il
 * sélectionne les actes par leur catégorie, et compterait donc l'insertion au JORG parmi les
 * statuts — alors que l'étude a nommé « le statut plus la DNSV », et elle seulement. Mesuré sur
 * SOC-2026-0005 : trois actes seraient comptés au lieu de deux.
 *
 * ⚠️ **Portée volontairement étroite.** Aucun autre document n'est réaligné sur son gabarit :
 * `document_fichiers` ne porte pas de `modele_acte_id`, l'appariement ne peut se faire que par
 * le nom, et un réalignement général reclasserait à l'aveugle des documents dont personne n'a
 * constaté qu'ils étaient mal rangés. Mesuré le 2026-12-08 : **4** documents concernés, tous
 * nommés « INSERTION » ou « Insertion au JORG ».
 *
 * Idempotente : elle ne touche que ce qui porte encore `acte_principal`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $cible = ModeleActe::where('nom', 'like', '%Insertion%')->value('type_document');

        // Le gabarit décide ; si personne ne le porte plus, on ne range rien au hasard.
        if ($cible === null || $cible === 'acte_principal') {
            return;
        }

        DocumentFichier::where('nom', 'like', '%nsertion%')
            ->where('categorie', 'acte_principal')
            ->update(['categorie' => $cible]);
    }

    public function down(): void
    {
        // Pas de retour en arrière : rendre `acte_principal` à ces documents les ferait compter
        // de nouveau parmi les actes timbrés, ce que cette migration existe pour empêcher.
    }
};
