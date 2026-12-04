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
}
