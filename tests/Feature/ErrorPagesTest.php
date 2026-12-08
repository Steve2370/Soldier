<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use RuntimeException;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::get('/_test/panne', fn () => throw new RuntimeException('détail interne secret'));
        Route::post('/_test/panne', fn () => throw new RuntimeException('détail interne secret'))
            ->withoutMiddleware(ValidateCsrfToken::class);
    }

    public function test_unknown_page_shows_the_soldier_404(): void
    {
        $this->get('/cette-page/nexiste-pas')
            ->assertNotFound()
            ->assertSee("Cette page n'existe pas.", false)
            ->assertSee('/cette-page/nexiste-pas')
            ->assertSee("Retour à l'accueil", false)
            ->assertSee('noindex');
    }

    public function test_requested_path_is_escaped_on_the_404(): void
    {
        $this->get('/%3Cscript%3Ealert(1)%3C%2Fscript%3E')
            ->assertNotFound()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;', false);
    }

    public function test_missing_model_also_shows_the_404(): void
    {
        Route::get('/_test/modele/{user}', fn (User $user) => 'ok')
            ->middleware(SubstituteBindings::class);

        $this->get('/_test/modele/999999')
            ->assertNotFound()
            ->assertSee("Cette page n'existe pas.", false);
    }

    public function test_server_error_shows_the_soldier_500_without_details(): void
    {
        $this->get('/_test/panne')
            ->assertStatus(500)
            ->assertSee('Le serveur a flanché.')
            ->assertSee('Réessayer')
            ->assertDontSee('détail interne secret')
            ->assertDontSee('RuntimeException');
    }

    public function test_retry_is_not_offered_after_a_failed_form(): void
    {
        $this->post('/_test/panne')
            ->assertStatus(500)
            ->assertSee('Le serveur a flanché.')
            ->assertDontSee('Réessayer');
    }

    public function test_500_page_still_renders_when_the_built_assets_are_missing(): void
    {
        Vite::useBuildDirectory('build-absent-'.bin2hex(random_bytes(4)));

        $this->get('/_test/panne')
            ->assertStatus(500)
            ->assertSee('Le serveur a flanché.');
    }

    public function test_debug_mode_keeps_the_developer_error_page(): void
    {
        config(['app.debug' => true]);

        $this->get('/_test/panne')
            ->assertStatus(500)
            ->assertSee('détail interne secret');
    }

    public function test_api_and_fetch_calls_get_json_not_html(): void
    {
        $this->get('/api/v2/nexiste-pas')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertDontSee('<html', false);

        $this->getJson('/nexiste-pas')
            ->assertNotFound()
            ->assertJsonStructure(['message']);

        $this->getJson('/_test/panne')
            ->assertStatus(500)
            ->assertJson(['message' => 'Server Error'])
            ->assertDontSee('détail interne secret');
    }
}
