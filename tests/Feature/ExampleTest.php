<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        // Sans ?lang, l'accueil redirige vers sa version dans la langue détectée
        $this->withHeader('Accept-Language', 'fr-FR')->get('/')->assertRedirect('/?lang=fr');
        $response = $this->get('/?lang=fr');

        $response->assertStatus(200);
    }
}
