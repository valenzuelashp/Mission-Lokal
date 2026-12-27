<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PublicSuspensionAppealRouteTest extends TestCase
{
    public function test_public_suspension_appeals_are_rate_limited(): void
    {
        $route = Route::getRoutes()->match(Request::create('/node-suspended/appeal', 'POST'));

        $this->assertContains('throttle:5,1', $route->middleware());
    }

    public function test_public_suspension_appeal_is_not_csrf_exempt(): void
    {
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));

        $this->assertIsString($bootstrap);
        $this->assertDoesNotMatchRegularExpression(
            '/[\'"]node-suspended\\/appeal[\'"]/',
            $bootstrap,
        );
    }
}
