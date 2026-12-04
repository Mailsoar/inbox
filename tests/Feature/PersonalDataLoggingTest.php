<?php

namespace Tests\Feature;

use App\Services\SpamAlertService;
use Tests\TestCase;

/**
 * Données personnelles hors des journaux et de Slack (T-033).
 */
class PersonalDataLoggingTest extends TestCase
{
    public function test_slack_alert_does_not_carry_the_full_address(): void
    {
        $method = new \ReflectionMethod(SpamAlertService::class, 'mask');

        $this->assertSame('a***@example.com', $method->invoke(app(SpamAlertService::class), 'alice.martin@example.com'));
    }

    public function test_known_personal_data_leaks_are_gone_from_the_code(): void
    {
        $root = base_path();
        $this->assertStringNotContainsString('pgaliegue33', file_get_contents("$root/app/Services/EmailServices/GmailService.php"));
        $this->assertStringNotContainsString("'imap_settings' => \$settings", file_get_contents("$root/app/Services/EmailServices/GenericImapService.php"));
        $this->assertStringNotContainsString("'subject' =>", implode('', array_filter(
            file("$root/app/Services/OptimizedEmailCheckService.php"),
            fn ($l) => str_contains($l, "'subject' => \$emailData['subject'] ?? 'no subject'") || str_contains($l, "\$foundEmails[\$testId]['subject']")
        )));
        $this->assertStringNotContainsString('pierre', file_get_contents("$root/.env.example"));
    }
}
