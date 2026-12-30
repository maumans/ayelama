<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Enregistrer après l'expiration de la session (2026-12-30).
 *
 * Le 302 vers /login gardait la méthode : le navigateur envoyait `PATCH /login`, d'où une page 405.
 * En POST, la redirection aboutissait, mais l'écran de connexion remplaçait la saisie.
 */
class SessionExpireeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth'])->any('/_essai-session', fn () => 'ok');
    }

    public static function ecritures(): array
    {
        return [['POST'], ['PUT'], ['PATCH'], ['DELETE']];
    }

    #[DataProvider('ecritures')]
    public function test_un_enregistrement_inertia_repond_401_sans_quitter_la_page(string $methode): void
    {
        $reponse = $this->call($methode, '/_essai-session', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml']);

        $reponse->assertStatus(401)->assertHeaderMissing('Location')->assertHeaderMissing('X-Inertia');
    }

    #[DataProvider('ecritures')]
    public function test_un_formulaire_ordinaire_est_renvoye_en_303_vers_la_connexion(string $methode): void
    {
        $this->call($methode, '/_essai-session')->assertStatus(303)->assertRedirect(route('login'));
    }

    public function test_une_visite_renvoie_toujours_a_la_connexion_puis_a_la_page_demandee(): void
    {
        $this->get('/_essai-session', ['X-Inertia' => 'true'])->assertStatus(302)->assertRedirect(route('login'));
        $this->assertSame(url('/_essai-session'), session('url.intended'));
    }

    public function test_se_deconnecter_apres_expiration_mene_a_la_connexion(): void
    {
        $this->post(route('logout'), [], ['X-Inertia' => 'true'])->assertStatus(303)->assertRedirect(route('login'));
    }

    public function test_un_appel_json_garde_son_401(): void
    {
        $this->patchJson('/_essai-session')->assertStatus(401)->assertJsonStructure(['message']);
    }

    public function test_une_session_valide_n_est_pas_touchee(): void
    {
        $this->actingAs(User::factory()->create())
            ->patch('/_essai-session', [], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
    }
}
