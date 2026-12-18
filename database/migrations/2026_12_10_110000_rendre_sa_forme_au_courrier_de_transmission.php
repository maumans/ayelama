<?php

use App\Models\ModeleCourrier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Le courrier « Transmission certificat authentique société » écrit la forme de la société.
 *
 * Il portait trois fois, en dur, « ${soc.denomination} – Société à Responsabilité Limitée
 * Unipersonnelle », et sert huit procédures : SARLU, SARL, SA, SAS, SASU, SNC, GIE et la
 * modification. Toute SAS recevait donc une lettre qui la déclarait SARLU — le défaut corrigé
 * le même jour sur l'insertion au JORG (décision #166). La forme devient `${soc.forme_libelle}`,
 * dérivée du type d'acte (`FormeSociete::libelleLong()`).
 *
 * Le gabarit n'est pas versionné (téléversé depuis l'écran Modèles) : la migration le modifie
 * **sur place**, après en avoir archivé l'original dans `modeles-archives/2026-12-10/`. Seul le
 * texte de la forme change — mise en forme, surlignage jaune de l'étude et autres balises
 * intacts. Le motif est cherché dans un seul fragment de texte : c'est le cas dans ce fichier
 * (vérifié le 2026-12-10) ; si Word l'avait découpé, la migration échouerait plutôt que de
 * laisser le courrier à moitié corrigé.
 *
 * ⚠️ **Non traité, signalé** : le courrier s'adresse à `${pp.civilite} ${pp.prenom_nom}` —
 * l'associé **unique**. Pour une SARL ou une SAS, la salutation et le destinataire sortent vides.
 * Qui le reçoit alors (le gérant, le président, le premier associé) est une décision de l'étude.
 *
 * Idempotente : sans effet si le texte ne s'y trouve plus, ou si le gabarit est absent.
 */
return new class extends Migration
{
    private const MOTIF = '${soc.denomination} – Société à Responsabilité Limitée Unipersonnelle';

    private const REMPLACEMENT = '${soc.denomination} – ${soc.forme_libelle}';

    public function up(): void
    {
        $modele = ModeleCourrier::where('chemin_fichier', 'like', '%transmission-c-auth-societe%')->first();

        if (! $modele || ! Storage::disk('local')->exists($modele->chemin_fichier)) {
            return;
        }

        $chemin = Storage::disk('local')->path($modele->chemin_fichier);
        $zip = new ZipArchive();

        if ($zip->open($chemin) !== true) {
            throw new RuntimeException("Gabarit illisible : {$modele->chemin_fichier}.");
        }

        $xml = $zip->getFromName('word/document.xml');
        $attendu = substr_count($xml, 'Société à Responsabilité Limitée Unipersonnelle');
        $nombre = substr_count($xml, self::MOTIF);

        if ($attendu === 0) {
            $zip->close();

            return;
        }

        if ($nombre !== $attendu) {
            $zip->close();

            throw new RuntimeException(
                "Le courrier {$modele->chemin_fichier} porte la forme en dur {$attendu} fois, dont "
                . "{$nombre} seulement d'un seul tenant : à corriger dans Word plutôt qu'à moitié ici."
            );
        }

        $archive = 'modeles-archives/2026-12-10/' . basename($modele->chemin_fichier);
        if (! Storage::disk('local')->exists($archive)) {
            Storage::disk('local')->put($archive, Storage::disk('local')->get($modele->chemin_fichier));
        }

        $zip->addFromString('word/document.xml', str_replace(self::MOTIF, self::REMPLACEMENT, $xml));
        $zip->close();
    }

    /** Pas de retour arrière : il redirait SARLU à toute société. L'original est archivé. */
    public function down(): void
    {
    }
};
