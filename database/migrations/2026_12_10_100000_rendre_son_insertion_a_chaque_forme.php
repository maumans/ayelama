<?php

use App\Models\Dossier;
use App\Models\DocumentFichier;
use App\Models\ModeleActe;
use App\Models\ModeleActeRattachement;
use App\Models\TypeActe;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Chaque forme retrouve **son** insertion au JORG.
 *
 * Le 2026-12-02, depuis l'écran Modèles, les insertions par forme ont été remplacées par une
 * seule, « Insertion au JORG » — l'ancienne insertion SARL renommée, son fichier remplacé par
 * `INSERTION_SARLU_balises.docx` (le balisage **de juillet**) et rattachée à huit procédures :
 * SARLU, SARL, SA, SAS, SASU, SNC, GIE et dissolution. Or ce fichier écrit en dur
 * « FORME : Société à Responsabilité Limitée Unipersonnelle « S.A.R.L.U » » et « GERANCE :
 * Monsieur ${ger.prenom_nom}, est nommé gérant » : toute SAS, SASU, SA, SNC ou GIE recevait
 * une insertion de SARLU, et une dissolution en recevait deux. Constaté le 2026-12-10
 * (`docs/kit-modeles/09`, A2) ; l'étude a choisi une insertion par forme.
 *
 * Ce que fait la migration :
 *   1. la ligne générique redevient « Insertion au JORG SARL », sur le gabarit final du
 *      2026-11-20, rattachée à la seule SARL — c'était son identité d'origine ;
 *   2. « Insertion au JORG SARLU », supprimée le même jour, est recréée sur le sien ;
 *   3. les insertions **déjà produites** sous le nom générique sont renommées au nom du gabarit
 *      de leur forme. Sans cela, la génération ne les reconnaîtrait pas comme présentes
 *      (correspondance par nom) et en produirait une seconde, et « Régénérer » ne retrouverait
 *      aucun gabarit actif de ce nom. Mesuré : deux documents, tous deux de SARLU en Édition.
 *      Leur **contenu** n'est pas touché — c'est l'acte produit, peut-être déjà corrigé ;
 *      « Régénérer » le refera sur le bon gabarit si l'étude le souhaite.
 *
 * SAS, SASU, SA, SNC et GIE n'ont **plus** d'insertion tant que la leur n'est pas balisée :
 * aucune insertion vaut mieux qu'une insertion qui ment sur la forme.
 *
 * ⚠️ **Bruyante** : là où la ligne générique existe (donc sur une base réelle), un gabarit
 * introuvable sur le disque comme dans `Documents reçus/` fait échouer la migration. La
 * migration du 2026-11-20 sautait en silence ce qu'elle ne trouvait pas.
 *
 * Idempotente : une fois la ligne générique renommée, il n'y a plus rien à faire. Sans effet
 * sur une base neuve (base de test) : le seeder y sème déjà une insertion par forme.
 */
return new class extends Migration
{
    private const GENERIQUE = 'Insertion au JORG';

    private const SOURCE = 'Documents reçus/Modèles finaux 2026-11';

    /** code => [nom du gabarit, fichier source relatif à SOURCE, destination] */
    private const PAR_FORME = [
        'SOC-SARL'  => ['Insertion au JORG SARL',  'SARL/insertion-sarl.docx',   'modeles/societe/insertion-sarl.docx'],
        'SOC-SARLU' => ['Insertion au JORG SARLU', 'SARLU/insertion-sarlu.docx', 'modeles/societe/insertion-sarlu.docx'],
    ];

    public function up(): void
    {
        $generique = ModeleActe::where('nom', self::GENERIQUE)->first();

        if (! $generique) {
            return;
        }

        foreach (self::PAR_FORME as $code => [$nom, $source, $destination]) {
            $typeActe = TypeActe::where('code', $code)->first()
                ?? throw new RuntimeException("Type d'acte {$code} introuvable.");

            $this->garantirFichier($source, $destination);

            // La ligne générique **est** l'ancienne insertion SARL : on lui rend son identité
            // plutôt que d'en créer une seconde. Si une ligne SARL a été recréée entre-temps, la
            // générique est seulement désactivée — jamais supprimée, c'est une saisie de l'étude.
            $modele = ModeleActe::where('nom', $nom)->first();
            if (! $modele && $code === 'SOC-SARL') {
                $modele = $generique;
            }

            $modele ??= new ModeleActe(['nom' => $nom]);
            $modele->fill([
                'nom'             => $nom,
                'type_document'   => 'insertion',
                'chemin_fichier'  => $destination,
                'version'         => '2.0',
                'est_actif'       => true,
                'applicable_tous' => false,
            ])->save();

            $modele->definirRoles(['insertion']);
            $modele->rattachements()->delete();
            $modele->rattachements()->create(['type_acte_id' => $typeActe->id, 'variante' => null]);

            $this->renommerLesInsertionsProduites($typeActe, $nom);
        }

        // Toujours là sous ce nom : une ligne SARL existait déjà, la générique ne sert plus.
        if ($generique->fresh()?->nom === self::GENERIQUE) {
            ModeleActeRattachement::where('modele_acte_id', $generique->id)->delete();
            $generique->update(['est_actif' => false]);
        }
    }

    private function garantirFichier(string $source, string $destination): void
    {
        if (Storage::disk('local')->exists($destination)) {
            return;
        }

        $chemin = base_path(self::SOURCE . '/' . $source);

        if (! is_file($chemin)) {
            throw new RuntimeException(
                "Gabarit introuvable : ni {$destination} dans le stockage, ni {$chemin}. "
                . "Activer l'insertion sans fichier produirait un document vierge."
            );
        }

        Storage::disk('local')->put($destination, file_get_contents($chemin));
    }

    private function renommerLesInsertionsProduites(TypeActe $typeActe, string $nom): void
    {
        $dossiers = Dossier::where('type_acte_id', $typeActe->id)->pluck('id');

        DocumentFichier::where('documentable_type', Dossier::class)
            ->whereIn('documentable_id', $dossiers)
            ->where('nom', self::GENERIQUE)
            ->update(['nom' => $nom]);
    }

    /**
     * Pas de retour arrière : il reconstruirait une insertion qui déclare SARLU toute société.
     */
    public function down(): void
    {
    }
};
