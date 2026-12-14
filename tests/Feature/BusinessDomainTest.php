<?php

namespace Tests\Feature;

use App\Helpers\EmailHelper;
use App\Models\EmailProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Domaine professionnel d'une adresse : l'unité du quota par domaine et du regroupement HubSpot
 * (T-067). Les cas sont choisis pour donner le même résultat avec la Public Suffix List (production)
 * et avec le repli à deux libellés (dev et tests, sans la liste).
 */
class BusinessDomainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->provider('gmail', ['gmail.com', 'googlemail.com']);
        config([
            'mailsoar.free_email_domains' => ['aol.com', 'onmicrosoft.com'],
            'mailsoar.free_email_domains_extra' => ' webmail.example, Other.Example ',
        ]);
    }

    private function provider(string $name, ?array $domains, string $type = 'b2c', bool $active = true): EmailProvider
    {
        return EmailProvider::create([
            'name' => $name, 'display_name' => ucfirst($name), 'provider_type' => $type,
            'is_valid' => $active, 'is_active' => $active, 'detection_priority' => 10, 'domains' => $domains,
        ]);
    }

    public function test_a_business_address_counts_on_its_registrable_domain(): void
    {
        $this->assertSame('acme.com', EmailHelper::businessDomain('alice@acme.com'));
        $this->assertSame('acme.com', EmailHelper::businessDomain('bob@mail.acme.com'));
        $this->assertSame('acme.com', EmailHelper::businessDomain('Bob@ACME.com'));
        $this->assertSame('acme.co.uk', EmailHelper::businessDomain('carol@shop.acme.co.uk'));
    }

    public function test_webmails_and_shared_tenants_have_no_business_domain(): void
    {
        foreach (['a@gmail.com', 'a@googlemail.com', 'a@mail.gmail.com', 'a@aol.com', 'a@webmail.example',
            'a@other.example', 'a@contoso.onmicrosoft.com'] as $address) {
            $this->assertNull(EmailHelper::businessDomain($address), $address);
        }
    }

    public function test_webmails_moved_to_a_provider_row_stay_exempt_without_that_row(): void
    {
        // Liste réelle de la config : l'exemption ne dépend pas des lignes free et sfr (revue de 063f8d6)
        config(['mailsoar.free_email_domains' => (require config_path('mailsoar.php'))['free_email_domains'],
            'mailsoar.free_email_domains_extra' => '']);

        $this->assertNull(EmailHelper::businessDomain('a@aliceadsl.fr'));
        $this->assertNull(EmailHelper::businessDomain('b@numericable.fr'));
        // Yahoo! JAPAN : pas la ligne yahoo, la config seule
        $this->assertNull(EmailHelper::businessDomain('c@yahoo.co.jp'));
    }

    public function test_a_public_suffix_falls_back_to_the_raw_domain(): void
    {
        // La PSL ne donne aucun domaine enregistrable pour co.uk : jamais d'échec silencieux
        $this->assertSame('co.uk', EmailHelper::businessDomain('a@co.uk'));
    }

    public function test_an_unreadable_address_has_no_business_domain(): void
    {
        foreach (['', 'no-at-sign', 'a@', 'a@localhost'] as $address) {
            $this->assertNull(EmailHelper::businessDomain($address), $address);
        }
    }

    public function test_a_provider_change_reaches_the_exemption(): void
    {
        $this->assertSame('newmail.example', EmailHelper::businessDomain('a@newmail.example'));

        $provider = $this->provider('newmail', ['newmail.example']);
        $this->assertNull(EmailHelper::businessDomain('a@newmail.example'));

        $provider->update(['provider_type' => 'b2b']);
        $this->assertSame('newmail.example', EmailHelper::businessDomain('a@newmail.example'));
    }

    public function test_an_inactive_webmail_row_still_exempts_and_null_domains_are_tolerated(): void
    {
        // Le type du fournisseur décide, pas son état : une ligne désactivée reste un webmail
        $this->provider('oldmail', ['oldmail.example'], 'b2c', false);
        $this->provider('icloud', null);

        $this->assertNull(EmailHelper::businessDomain('a@oldmail.example'));
        $this->assertSame('acme.com', EmailHelper::businessDomain('a@acme.com'));
    }
}
