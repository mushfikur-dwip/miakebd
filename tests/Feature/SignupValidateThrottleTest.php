<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * POST auth/signup/register-validation answers "The phone has already been
 * taken." for a number that has an account, so it is an oracle for whether a
 * given Bangladeshi mobile number shops here. The wording stays (the signup
 * screen needs it); the endpoint gets its own named bucket so one caller
 * cannot walk a range through it.
 */
class SignupValidateThrottleTest extends TestCase
{
    public function test_register_validation_has_its_own_named_bucket(): void
    {
        $route = Route::getRoutes()->match(
            Request::create('/api/auth/signup/register-validation', 'POST')
        );

        $this->assertContains('throttle:30,1,signup-validate', $route->gatherMiddleware());
    }
}
