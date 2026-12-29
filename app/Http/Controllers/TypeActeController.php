<?php

namespace App\Http\Controllers;

use App\Enums\EtapeDossier;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Services\ActesGeneratorService;
use App\Support\DocumentsVente;
use App\Support\VariantesTypeActe;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TypeActeController extends Controller
{
    /**
     * Actes qu'une procédure produira, avant que le dossier existe.
     *
     * Alimente la carte « Actes à produire » du récapitulatif de l'assistant. Elle était jusqu'ici
     * remplie depuis `TypeActe::modeles()`, c'est-à-dire l'ancienne colonne `type_acte_id` : elle
     * annonçait donc autre chose que ce qui serait généré — un gabarit partagé n'y figurait pas, un
     * gabarit détaché y restait, et les variantes étaient purement ignorées.
     *
     * Le calcul se fait ici et non en JavaScript : la résolution rôle × variante × `applicable_tous`
     * est la règle métier, et l'écrire une seconde fois côté client garantirait la divergence entre
     * ce qui est annoncé et ce qui est produit.
     */
    public function actesPrevus(Request $request, TypeActe $typeActe, ActesGeneratorService $generateur)
    {
        // Même porte que la création d'un dossier : cet aperçu ne révèle rien de plus que ce que
        // l'assistant montrera à la ligne suivante.
        $this->authorize('create', Dossier::class);

        // Le questionnaire stocke les **libellés** (« Conseil d'Administration »), comme tout `select`
        // du projet : les deux écritures sont acceptées, puis ramenées à la valeur technique.
        $parLibelle = array_column(VariantesTypeActe::options($typeActe->code), 'valeur', 'label');
        $connues = [...array_values($parLibelle), ...array_keys($parLibelle)];

        $data = $request->validate([
            'variantes'   => ['sometimes', 'array'],
            'variantes.*' => ['string', Rule::in($connues)],
            // Les ventes : les réponses dont dépendent la variante et le choix des documents.
            'donnees'     => ['sometimes', 'array'],
        ]);

        $variantes = array_values(array_unique(array_map(
            fn (string $v) => $parLibelle[$v] ?? $v,
            $data['variantes'] ?? [],
        )));

        $donnees = array_intersect_key($data['donnees'] ?? [], array_flip(DocumentsVente::CLES));
        if (DocumentsVente::concerne($typeActe->code)) {
            $variantes = array_map(fn ($v) => $v->valeur(), VariantesTypeActe::depuisQuestionnaire($typeActe->code, $donnees));
        }

        // Tels qu'ils seront produits à l'entrée en Édition.
        $actes = DocumentsVente::retenir(
            $typeActe->code,
            $generateur->actesPrevus($typeActe, $variantes),
            $donnees,
            EtapeDossier::Edition,
        );

        return response()->json([
            'actes' => array_map(fn (array $a) => [
                'nom'           => $a['nom'],
                'type_document' => $a['type_document'],
                'role_label'    => ModeleActe::TYPES_DOCUMENT[$a['type_document']] ?? $a['type_document'],
                // `false` = la procédure attend ce document mais aucun gabarit actif ne le produit.
                // Le signaler ici, c'est permettre de le découvrir avant de créer le dossier plutôt
                // qu'en générant.
                'a_gabarit'     => $a['a_gabarit'],
            ], $actes),
        ]);
    }
}
