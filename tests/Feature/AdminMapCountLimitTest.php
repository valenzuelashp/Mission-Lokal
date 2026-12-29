<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureBarangayIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminMapCountLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureBarangayIsActive::class]);

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('account_id');
            $table->string('role');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('concerns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->string('title');
            $table->text('description');
            $table->string('address_text')->nullable();
            $table->string('status');
            $table->string('severity')->nullable();
            $table->text('location')->nullable();
            $table->timestamps();
        });
        Schema::create('concern_media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('concern_id');
        });
        Schema::create('missions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('barangay_id');
            $table->uuid('concern_id');
            $table->string('status');
        });

        DB::connection()->getPdo()->sqliteCreateFunction('ST_X', fn ($location) => 120.9934);
        DB::connection()->getPdo()->sqliteCreateFunction('ST_Y', fn ($location) => 14.5173);
    }

    protected function tearDown(): void
    {
        foreach (['missions', 'concern_media', 'concerns', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_map_pin_limit_does_not_truncate_totals_or_filter_counts(): void
    {
        $barangayId = (string) Str::uuid();
        $admin = User::forceCreate([
            'barangay_id' => $barangayId,
            'account_id' => 'ADM-1',
            'role' => 'admin',
            'first_name' => 'Test',
            'last_name' => 'Admin',
            'is_active' => true,
        ]);
        $this->concern($barangayId, 'Flooded roadway', 'submitted', 'low', 'flood');
        $this->concern($barangayId, 'Fire near streetlight', 'active', 'critical', 'fire');

        $this->actingAs($admin)
            ->get('/admin/map?limit=1', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(1, 'props.pins')
            ->assertJsonPath('props.total_pins', 2)
            ->assertJsonPath('props.counts.sev_all', 2)
            ->assertJsonPath('props.counts.sev_critical', 1)
            ->assertJsonPath('props.counts.sev_low', 1)
            ->assertJsonPath('props.counts.status_active', 1)
            ->assertJsonPath('props.counts.status_pending', 1)
            ->assertJsonPath('props.counts.type_fire', 1)
            ->assertJsonPath('props.counts.type_flood', 1);
    }

    private function concern(string $barangayId, string $title, string $status, string $severity, string $address): void
    {
        DB::table('concerns')->insert([
            'id' => (string) Str::uuid(),
            'barangay_id' => $barangayId,
            'title' => $title,
            'description' => '',
            'address_text' => $address,
            'status' => $status,
            'severity' => $severity,
            'location' => 'POINT(120.9934 14.5173)',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
