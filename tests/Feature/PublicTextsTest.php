<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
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

    public function test_the_expired_page_and_the_email_field_speak_the_visitor_language(): void
    {
        app()->setLocale('en');
        $html = view('errors.419')->render();
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('Redirecting…', $html);

        // Nom accessible du champ : un libellé, pas l'adresse d'exemple (revue r15)
        $this->get('/?lang=fr')->assertSee('Votre adresse email');
    }
}
