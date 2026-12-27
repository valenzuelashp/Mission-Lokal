<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class GovernmentIdRouteHardeningTest extends TestCase
{
    public function test_government_id_routes_use_record_identifiers_instead_of_storage_paths(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('admin.view-registration-id'));
        $this->assertNotNull(Route::getRoutes()->getByName('admin.view-resident-id'));
        $this->assertNull(Route::getRoutes()->getByName('admin.view-id'));

        $controller = file_get_contents(app_path('Http/Controllers/Admin/VerificationController.php'));

        $this->assertIsString($controller);
        $this->assertStringContainsString('viewRegistrationId(Request $request, string $registration)', $controller);
        $this->assertStringContainsString('viewResidentId(Request $request, string $resident)', $controller);
        $this->assertStringNotContainsString('public function viewId(Request $request, string $path)', $controller);
        $this->assertStringContainsString('Cache-Control', $controller);
        $this->assertStringContainsString('X-Frame-Options', $controller);
    }
}
