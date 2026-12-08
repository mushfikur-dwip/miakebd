<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteActionsTest extends TestCase
{
    public function test_every_registered_controller_route_has_a_public_action(): void
    {
        foreach (Route::getRoutes() as $route) {
            $action = $route->getAction('controller');
            if (!is_string($action) || !str_contains($action, '@')) {
                continue;
            }

            [$controller, $method] = explode('@', $action, 2);
            $message = $route->uri() . ' points to ' . $action;

            $this->assertTrue(method_exists($controller, $method), $message);
            $this->assertTrue((new \ReflectionMethod($controller, $method))->isPublic(), $message);
        }
    }
}
