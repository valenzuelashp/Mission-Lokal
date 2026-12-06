<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LanguagePreferenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('role');
            $table->timestamps();
        });
        $migration = require base_path('database/migrations/2026_12_06_000005_add_preferred_locale_to_users_table.php');
        $migration->up();
    }

    public function test_guest_language_preference_is_kept_in_a_persistent_cookie(): void
    {
        $this->from('/')
            ->post('/language', ['locale' => 'en'])
            ->assertRedirect('/')
            ->assertCookie('mission_lokal_locale', 'en')
            ->assertSessionHas('preferred_locale', 'en');

        $this->withCookie('mission_lokal_locale', 'en')
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
    }

    public function test_language_preference_can_be_saved_without_a_page_redirect(): void
    {
        $this->postJson('/language', ['locale' => 'en'])
            ->assertOk()
            ->assertJson(['locale' => 'en'])
            ->assertCookie('mission_lokal_locale', 'en')
            ->assertSessionHas('preferred_locale', 'en');
    }

    public function test_filipino_is_the_guest_default_locale(): void
    {
        config(['app.locale' => 'fil']);

        $this->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'fil'));
    }

    public function test_authenticated_language_preference_is_saved_to_the_account(): void
    {
        $user = User::query()->create([
            'role' => 'resident',
        ]);
        $this->assertSame('fil', $user->fresh()->preferred_locale);

        $this->withoutMiddleware(HandleInertiaRequests::class)
            ->actingAs($user)
            ->from('/')
            ->post('/language', ['locale' => 'en'])
            ->assertRedirect('/')
            ->assertCookie('mission_lokal_locale', 'en');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'preferred_locale' => 'en',
        ]);

        $this->assertSame('en', $user->fresh()->preferred_locale);
    }

    public function test_only_supported_languages_can_be_selected(): void
    {
        $this->from('/')
            ->post('/language', ['locale' => 'xx'])
            ->assertSessionHasErrors('locale');
    }
}
