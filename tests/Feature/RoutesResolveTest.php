<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Chaque route pointe vers une méthode qui existe : une route orpheline répondait 500
 * (admin.emails.show, admin.providers.show, T-053).
 */
class RoutesResolveTest extends TestCase
{
    public function test_every_controller_route_points_at_an_existing_method(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (! str_contains($action, '@')) {
                continue;
            }
            [$class, $method] = explode('@', $action);
            if (! method_exists($class, $method)) {
                $missing[] = $route->uri().' -> '.$action;
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_every_view_named_in_the_code_exists(): void
    {
        // Une méthode présente qui rend une vue absente répondait aussi 500 (admin.tests.show, revue r14)
        $missing = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/\\bview\\(\\s*'([a-z0-9_.-]+)'/i", file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $view) {
                if (! view()->exists($view)) {
                    $missing[] = $view.' ('.str_replace(base_path().'/', '', $file->getPathname()).')';
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }
}
