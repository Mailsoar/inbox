<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * La page « Logs » lit les fichiers quotidiens du canal daily (T-012).
 */
class AdminLogsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // Jamais le storage du site en service : un dossier jetable
        $this->dir = sys_get_temp_dir().'/inbox-logs-test-'.uniqid();
        File::makeDirectory($this->dir.'/logs', 0775, true);
        $this->app->useStoragePath($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function admin(): AdminUser
    {
        return AdminUser::create(['name' => 'S', 'email' => 's@example.com', 'role' => 'super_admin', 'is_active' => true]);
    }

    public function test_the_page_reads_the_daily_file_of_the_requested_day(): void
    {
        $today = now()->format('Y-m-d');
        File::put($this->dir."/logs/laravel-{$today}.log", "[{$today} 10:00:00] local.ERROR: daily-entry-marker\n");
        File::put($this->dir.'/logs/laravel.log', "[2026-01-01 10:00:00] local.ERROR: stale-single-file\n");

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.logs.index'))
            ->assertOk()
            ->assertSee('daily-entry-marker')
            ->assertDontSee('stale-single-file');
    }

    public function test_a_date_cannot_point_outside_the_log_folder(): void
    {
        File::put($this->dir.'/secret.log', "[2026-01-01 10:00:00] local.ERROR: outside-marker\n");

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.logs.index', ['date' => '../secret']))
            ->assertOk()
            ->assertDontSee('outside-marker');
    }

    public function test_the_old_single_log_file_is_no_longer_read(): void
    {
        // Sans fichier quotidien, la page reste vide au lieu d'afficher l'ancien laravel.log (T-062),
        // même pour une entrée du jour demandé
        $today = now()->format('Y-m-d');
        File::put($this->dir.'/logs/laravel.log', "[{$today} 10:00:00] local.ERROR: single-file-today\n");

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.logs.index'))
            ->assertOk()
            ->assertDontSee('single-file-today');
    }
}
