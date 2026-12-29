<?php

namespace Tests\Feature;

use App\Enums\VarianteSau;
use App\Models\Partie;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Support\VariantesTypeActe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Le questionnaire de constitution SAU (`creation_sau`) et les listes qu'il partage avec PHP
 * (décisions #193 à #195).
 */
class QuestionnaireSauTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function listeJs(string $nom): array
    {
        $js = file_get_contents(resource_path('js/data/questionnaires.js'));
        $this->assertSame(1, preg_match("/export const {$nom} = \[(.*?)\];/s", $js, $m), "{$nom} est introuvable dans questionnaires.js.");
        preg_match_all('/"([^"]+)"|\'([^\']+)\'/', $m[1], $v, PREG_SET_ORDER);

        return array_map(fn ($x) => ($x[2] ?? '') ?: $x[1], $v);
    }

    public function test_les_fonctions_de_l_administrateur_general_php_et_js_sont_identiques(): void
    {
        $this->assertSame(Partie::FONCTIONS_ADMINISTRATEUR_GENERAL, $this->listeJs('FONCTIONS_ADMINISTRATEUR_GENERAL'));
        $this->assertContains(Partie::FONCTION_ADMINISTRATEUR_GENERAL, Partie::FONCTIONS_ADMINISTRATEUR_GENERAL);
    }

    public function test_les_modes_d_administration_php_et_js_sont_identiques(): void
    {
        // Le questionnaire stocke le libellé : une lettre d'écart et la variante ne se résout plus,
        // donc aucun acte ne sort, sans erreur.
        $this->assertSame(array_map(fn (VarianteSau $v) => $v->label(), VarianteSau::cases()), $this->listeJs('MODES_ADMINISTRATION_SAU'));
        foreach (VarianteSau::cases() as $cas) {
            $this->assertSame([$cas], VarianteSau::depuisDonnees($cas->label()));
        }
    }

    public function test_l_ecran_de_creation_connait_le_champ_de_chaque_variante(): void
    {
        // Sans son champ, l'aperçu des actes de l'assistant ignore la variante choisie.
        $jsx = file_get_contents(resource_path('js/Pages/Dossiers/Create.jsx'));
        $this->assertSame(1, preg_match('/const CHAMPS_VARIANTE = \[(.*?)\]/', $jsx, $m));

        foreach ((new \ReflectionClassConstant(VariantesTypeActe::class, 'REGISTRE'))->getValue() as $code => $enum) {
            // Une vente croise deux réponses : elles passent par CHAMPS_CHOIX_VENTE (VenteLot2Test).
            if ($enum === \App\Enums\VarianteVente::class) {
                continue;
            }

            $this->assertNotSame([], array_filter($enum::clesQuestionnaire(), fn ($c) => str_contains($m[1], "'{$c}'")),
                "Create.jsx : CHAMPS_VARIANTE ne connaît aucun champ de {$code}.");
        }
    }

    public function test_les_actes_annonces_suivent_le_mode_choisi(): void
    {
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->seed(\Database\Seeders\ModeleActeSeeder::class);
        $type = TypeActe::where('code', 'SOC-SAU')->firstOrFail();

        $produits = function (array $variantes) use ($type) {
            $roles = array_column(array_filter(app(ActesGeneratorService::class)->actesPrevus($type, $variantes), fn ($a) => $a['a_gabarit']), 'type_document');
            sort($roles);

            return $roles;
        };

        $this->assertSame(['attestation', 'bulletin', 'depot_actes', 'dnsv', 'rccm', 'rccm'], $produits(['conseil_administration']));
        $this->assertSame(['attestation', 'bulletin', 'dnsv', 'rccm', 'statuts'], $produits(['administrateur_general']));

        // L'écran envoie les libellés, l'API technique les valeurs : même réponse.
        $user = User::factory()->create();
        $user->syncRoles([\App\Enums\RoleUtilisateur::Notaire]);
        $reponse = fn (string $v) => $this->actingAs($user)->getJson(route('types_actes.actes_prevus', ['typeActe' => $type, 'variantes' => [$v]]))->assertOk()->json('actes');
        $this->assertSame($reponse('administrateur_general'), $reponse('Administrateur Général'));
    }

    public function test_l_administrateur_general_produit_les_pieces_d_un_dirigeant(): void
    {
        $this->assertSame('gerant', Partie::jeuParRole()['administrateur_general']);
    }
}
