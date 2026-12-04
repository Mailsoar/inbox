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
        // Une méthode présente qui rend une vue absente répondait aussi 500 (admin.tests.show, revue r14).
        // view('x'), View::make('x'), view: 'x' (Mailable), et dans les vues @extends/@include/@component.
        $patterns = [
            app_path() => ['/\\b(?:view|View::make)\\(\\s*[\'"]([a-z0-9_.:-]+)[\'"]/i', '/\\bview:\\s*[\'"]([a-z0-9_.:-]+)[\'"]/i'],
            resource_path('views') => ['/@(?:extends|include|component)\\(\\s*[\'"]([a-z0-9_.:-]+)[\'"]/i'],
            base_path('routes') => ['/\\b(?:view|Route::view)\\(\\s*[\'"]([a-z0-9_.:\/-]+)[\'"](?:\\s*,\\s*[\'"]([a-z0-9_.:-]+)[\'"])?/i'],
        ];
        $missing = [];
        foreach ($patterns as $dir => $regexes) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                foreach ($regexes as $regex) {
                    preg_match_all($regex, $source, $m, PREG_SET_ORDER);
                    foreach ($m as $match) {
                        // Route::view('/uri', 'vue') : la vue est le second argument
                        $view = ($match[2] ?? '') !== '' ? $match[2] : $match[1];
                        if (! str_contains($view, '/') && ! view()->exists($view)) {
                            $missing[] = $view.' ('.str_replace(base_path().'/', '', $file->getPathname()).')';
                        }
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
    }
}
