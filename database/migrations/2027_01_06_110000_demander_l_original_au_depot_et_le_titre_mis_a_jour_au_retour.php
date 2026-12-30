<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La Conservation foncière garde le titre original au dépôt et rend le titre mis à jour. L'écran ne
 * connaissait que les pièces du retour, et y réclamait l'original (test du 2026-12-30).
 *
 * Seules les démarches dont le retour attendu est le titre mis à jour changent, et seulement si elles
 * ne sont pas encore revenues : une démarche terminée garde ses pièces telles quelles.
 */
return new class extends Migration
{
    private const ORIGINAL = 'Titre foncier original';

    private const MIS_A_JOUR = 'Titre foncier mis à jour';

    public function up(): void
    {
        Schema::table('baremes', fn (Blueprint $t) => $t->json('pieces_au_depot')->nullable()->after('pieces_requises'));
        Schema::table('document_fichiers', fn (Blueprint $t) => $t->boolean('au_depot')->default(false)->after('est_fourni'));

        foreach (DB::table('baremes')->where('retour_attendu', self::MIS_A_JOUR)->get(['id', 'pieces_requises']) as $bareme) {
            $pieces = json_decode($bareme->pieces_requises ?? '[]', true) ?: [];
            if (in_array(self::ORIGINAL, $pieces, true)) {
                DB::table('baremes')->where('id', $bareme->id)->update([
                    'pieces_au_depot' => json_encode([self::ORIGINAL]),
                    'pieces_requises' => json_encode($this->echanger($pieces, self::ORIGINAL, self::MIS_A_JOUR)),
                ]);
            }
        }

        foreach ($this->originaux()->whereNotIn('formalites.statut', ['retour_recu'])->get(['document_fichiers.*']) as $piece) {
            DB::table('document_fichiers')->where('id', $piece->id)->update(['au_depot' => true]);
            $formalite = ['documentable_type' => $piece->documentable_type, 'documentable_id' => $piece->documentable_id];
            if (! DB::table('document_fichiers')->where($formalite + ['nom' => self::MIS_A_JOUR])->exists()) {
                DB::table('document_fichiers')->insert($formalite + [
                    'nom' => self::MIS_A_JOUR, 'categorie' => 'piece_justificative', 'est_requis' => true, 'est_fourni' => false,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('baremes')->whereNotNull('pieces_au_depot')->get(['id', 'pieces_au_depot', 'pieces_requises']) as $bareme) {
            $depot = json_decode($bareme->pieces_au_depot, true) ?: [];
            $retour = json_decode($bareme->pieces_requises ?? '[]', true) ?: [];
            if (in_array(self::ORIGINAL, $depot, true)) {
                $retour = $this->echanger($retour, self::MIS_A_JOUR, self::ORIGINAL);
            }
            DB::table('baremes')->where('id', $bareme->id)->update(['pieces_requises' => json_encode(array_values(array_unique([...$retour, ...$depot])))]);
        }

        // La pièce ajoutée part si elle est restée vide ; un fichier déjà téléversé se garde.
        foreach ($this->originaux()->where('document_fichiers.au_depot', true)->get(['document_fichiers.*']) as $piece) {
            DB::table('document_fichiers')->where('documentable_type', $piece->documentable_type)->where('documentable_id', $piece->documentable_id)
                ->where('nom', self::MIS_A_JOUR)->where('est_fourni', false)->whereNull('version_actuelle_id')->delete();
        }

        Schema::table('document_fichiers', fn (Blueprint $t) => $t->dropColumn('au_depot'));
        Schema::table('baremes', fn (Blueprint $t) => $t->dropColumn('pieces_au_depot'));
    }

    /** Les « titres originaux » demandés par une démarche qui rend le titre mis à jour. */
    private function originaux()
    {
        return DB::table('document_fichiers')
            ->join('formalites', 'formalites.id', '=', 'document_fichiers.documentable_id')
            ->where('document_fichiers.documentable_type', \App\Models\Formalite::class)
            ->where('document_fichiers.nom', self::ORIGINAL)
            ->where('formalites.retour_attendu', self::MIS_A_JOUR);
    }

    /** @param array<int, string> $pieces */
    private function echanger(array $pieces, string $de, string $a): array
    {
        return array_values(array_unique(array_map(fn (string $p) => $p === $de ? $a : $p, $pieces)));
    }
};
