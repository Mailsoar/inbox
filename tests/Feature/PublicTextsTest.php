<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Textes du parcours public : aucune clé de traduction brute (T-056).
 */
class PublicTextsTest extends TestCase
{
    public function test_an_expired_session_shows_a_sentence_not_a_translation_key(): void
    {
        $page = $this->get('/my-tests?expired=1')->assertOk();

        $page->assertDontSee('messages.', false);
        $page->assertSee('Session expired. Please login again.');
    }

    public function test_validation_errors_are_in_french_for_a_french_visitor(): void
    {
        app()->setLocale('fr');

        $error = Validator::make(['visitor_email' => 'x'], ['visitor_email' => 'email'])->errors()->first();

        $this->assertSame('Le champ adresse email doit être une adresse email valide.', $error);
    }

    public function test_the_french_footer_and_header_are_in_french(): void
    {
        $page = $this->get('/?lang=fr')->assertOk();

        $page->assertSee('https://www.mailsoar.com/fr/politique-de-confidentialite/', false);
        $page->assertSee('Être recontacté');
        $page->assertDontSee('Legal notice');
    }

    public function test_an_expired_admin_session_goes_back_to_the_admin(): void
    {
        $this->app->instance('request', Request::create('/admin/tests', 'POST'));

        $html = view('errors.419')->render();

        $this->assertStringContainsString(route('admin.dashboard'), $html);
        $this->assertStringNotContainsString('expired=1', $html);
    }

    public function test_the_expired_page_speaks_the_visitor_language(): void
    {
        // Rendue par le gestionnaire d'exceptions, avant tout contrôleur : langue de la session ou du
        // navigateur, pas celle par défaut de l'application (revue r16)
        app()->setLocale('en');
        $this->withSession(['language' => 'fr'])->get('/');
        $html = view('errors.419')->render();
        $this->assertStringContainsString('<html lang="fr">', $html);
        $this->assertStringContainsString('Redirection…', $html);

        // Nom accessible du champ : un libellé, pas l'adresse d'exemple (revue r15)
        $this->get('/?lang=fr')->assertSee('<label for="visitor_email" class="sr-only">Votre adresse email</label>', false);
    }

    public function test_an_expired_page_without_session_language_follows_the_browser(): void
    {
        // Chemin réel : jeton CSRF refusé par le middleware, page rendue par le gestionnaire d'exceptions
        $this->app['env'] = 'local';
        Route::post('/__csrf-probe', fn () => 'ok')->middleware('web');

        $page = $this->withHeader('Accept-Language', 'fr-FR,fr;q=0.9')->post('/__csrf-probe');

        $page->assertStatus(419);
        $this->assertStringContainsString('<html lang="fr">', $page->getContent());
    }

    public function test_the_spf_card_says_when_the_spf_domain_was_guessed(): void
    {
        app()->setLocale('fr');
        $card = fn (?string $guessed) => view('test.partials.compliance-card', [
            'check' => ['status' => 'pass', 'passed' => 1, 'total' => 1], 'label' => 'SPF', 'description' => '',
            'icon' => '', 'dns' => ['record' => 'v=spf1 -all'], 'dnsKey' => 'spf', 'spfGuessedDomain' => $guessed,
        ])->render();

        // Sans Return-Path, le SPF est lu sur le domaine From : le visiteur doit le savoir (T-064)
        $this->assertStringContainsString('SPF vérifié sur brand.example', $card('brand.example'));
        $this->assertStringNotContainsString('SPF vérifié sur', $card(null));
    }
}
