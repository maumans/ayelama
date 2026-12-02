<?php

namespace Tests\Feature;

use App\Models\Client;
use Tests\TestCase;

/**
 * La fiche projetée par le serveur doit porter **tout** ce que la modale d'édition affiche.
 *
 * Le défaut d'origine, constaté par l'étude le 2026-12-02 : ouvrir la fiche d'un associé depuis
 * un dossier montrait un nom de famille et des prénoms vides, alors qu'il s'agissait bien d'une
 * modification. `Dossiers/Show` n'envoyait que neuf champs d'identité d'affichage, et
 * `champsFiche()` (ModalNouveauClient.jsx) remplit avec les valeurs vides d'`EMPTY_CLIENT`
 * tout ce qu'il ne reçoit pas.
 *
 * Ce n'était pas qu'un affichage : la modale poste `form` **en entier**, et toutes les règles
 * de `ClientController::regles()` sont `nullable`. Enregistrer aurait effacé en base la date de
 * naissance, le lieu de naissance, le domicile, la situation matrimoniale et l'e-mail — sans
 * un mot. Seul `nom_famille` (`required_if`) aurait protesté, en 422.
 *
 * La duplication PHP/JS est inévitable (la modale a besoin d'un gabarit vide avant toute
 * réponse serveur) : ce test la verrouille, comme le dépôt le fait pour les listes
 * matrimoniales, les variantes de société et l'objet social.
 */
class ParitesFicheClientTest extends TestCase
{
    private const JS = 'resources/js/Components/ModalNouveauClient.jsx';

    public function test_la_fiche_projetee_porte_tous_les_champs_de_la_modale(): void
    {
        $modale  = $this->champsDeLaModale();
        $projete = array_keys((new Client)->pourFiche());

        $manquants = array_values(array_diff($modale, $projete));

        $this->assertSame(
            [],
            $manquants,
            "Client::pourFiche() ne projette pas " . count($manquants) . ' champ(s) que la modale '
            . "d'édition affiche : " . implode(', ', $manquants) . '. Ces champs paraîtront vides '
            . "à l'écran, et un enregistrement les effacerait en base.",
        );
    }

    /**
     * L'inverse : un champ projeté mais absent de la modale n'est pas une faute en soi
     * (`id` et `prenom_nom` sont là pour l'affichage), mais tout autre écart signale une
     * colonne ajoutée d'un seul côté.
     */
    public function test_la_modale_couvre_tous_les_champs_projetes(): void
    {
        $modale  = $this->champsDeLaModale();
        $projete = array_keys((new Client)->pourFiche());

        $this->assertSame(
            [],
            array_values(array_diff($projete, $modale, ['id', 'prenom_nom'])),
            'Un champ est projeté vers la modale sans y avoir de saisie : ajoutez-le à '
            . "EMPTY_CLIENT et au formulaire, ou excluez-le via Client::HORS_FICHE.",
        );
    }

    /** Les champs qu'`EMPTY_CLIENT` déclare, lus dans la source du composant. */
    private function champsDeLaModale(): array
    {
        $source = file_get_contents(base_path(self::JS));

        $this->assertSame(
            1,
            preg_match('/const EMPTY_CLIENT = \{(.+?)\n\};/s', $source, $m),
            'EMPTY_CLIENT est introuvable dans ' . self::JS . ' : ce test ne sait plus où lire '
            . 'les champs de la modale, mettez-le à jour en même temps.',
        );

        // Plusieurs champs par ligne dans la déclaration : lire après chaque virgule aussi,
        // et pas seulement en début de ligne.
        preg_match_all('/(?:^|,)\s*([a-z_]+)\s*:/m', $m[1], $cles);

        $this->assertNotEmpty($cles[1], 'Aucun champ lu dans EMPTY_CLIENT.');

        return $cles[1];
    }
}
