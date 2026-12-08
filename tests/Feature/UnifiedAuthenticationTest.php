<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class UnifiedAuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('phone')->nullable();
            $table->string('country_code')->nullable();
            $table->unsignedTinyInteger('role')->default(1);
            $table->string('company_name')->nullable();
            $table->string('document')->nullable();
            $table->string('profile_image')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('admins');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_buyer_and_seller_legacy_urls_redirect_to_shared_pages(): void
    {
        $this->get('/buyer_register')->assertRedirect(route('register', ['role' => 'buyer']));
        $this->get('/seller_register')->assertRedirect(route('register', ['role' => 'seller']));
        $this->get('/buyer/login')->assertRedirect(route('login'));
        $this->get('/seller/login')->assertRedirect(route('login'));
        $this->get('/login')->assertOk()->assertSee('Welcome back');
        $this->get('/register')->assertOk()->assertSee('Register as');
    }

    public function test_buyer_registration_stores_local_phone_and_completes_with_development_otp(): void
    {
        $this->app['env'] = 'development';
        Mail::fake();

        $this->postJson('/register', [
            'role' => 'buyer',
            'name' => 'Web Test Buyer',
            'email' => 'web-test-buyer@example.com',
            'country_code' => '+91',
            'phone' => '9876543210',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
        ])->assertCreated()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.verification_required', true);

        $this->assertDatabaseHas('users', [
            'email' => 'web-test-buyer@example.com',
            'country_code' => '+91',
            'phone' => '9876543210',
        ]);

        $userId = User::where('email', 'web-test-buyer@example.com')->value('id');
        $this->postJson('/register/verify', [
            'user_id' => $userId,
            'otp' => '1234',
        ])->assertOk()
            ->assertJsonPath('data.redirect', route('buyer.dashboard'));

        $this->assertAuthenticated();
    }

    public function test_seller_registration_keeps_approval_workflow_and_local_phone_storage(): void
    {
        Mail::fake();

        $response = $this->post('/register', [
            'role' => 'seller',
            'name' => 'Web Test Seller',
            'email' => 'web-test-seller@example.com',
            'country_code' => '+92',
            'phone' => '3012345678',
            'company_name' => 'Test Company',
            'document' => UploadedFile::fake()->createWithContent(
                'business.pdf',
                "%PDF-1.4\nTest document\n%%EOF"
            ),
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.role', 'seller')
            ->assertJsonPath('data.approval_required', true);

        $seller = User::where('email', 'web-test-seller@example.com')->firstOrFail();
        $this->assertSame('3012345678', $seller->phone);
        $this->assertSame('+92', $seller->country_code);
        $this->assertSame(2, (int) $seller->role);

        $documentPath = public_path($seller->document);
        if (is_file($documentPath)) {
            unlink($documentPath);
        }
    }

    public function test_login_requests_role_selection_for_legacy_cross_role_phone_collisions(): void
    {
        $this->app['env'] = 'development';
        User::create([
            'name' => 'Buyer account',
            'email' => 'buyer-role@example.com',
            'password' => 'StrongPassword123',
            'country_code' => '+91',
            'phone' => '9876543210',
            'role' => 1,
        ]);
        User::create([
            'name' => 'Seller account',
            'email' => 'seller-role@example.com',
            'password' => 'StrongPassword123',
            'country_code' => '+91',
            'phone' => '9876543210',
            'role' => 2,
            'is_active' => true,
        ]);

        $payload = [
            'country_code' => '+91',
            'phone' => '9876543210',
        ];
        $this->postJson('/login/otp/verify', $payload + [
            'role' => 'buyer',
            'otp' => '1234',
        ])->assertUnauthorized();

        $this->postJson('/login/otp/send', $payload)
            ->assertStatus(409)
            ->assertJsonPath('data.role_required', true)
            ->assertJsonPath('data.available_roles.0', 'buyer')
            ->assertJsonPath('data.available_roles.1', 'seller');

        $this->postJson('/login/otp/send', $payload + [
            'role' => 'buyer',
            'password' => 'StrongPassword123',
        ])->assertOk()
            ->assertJsonPath('data.role', 'buyer');

        $this->postJson('/login/otp/verify', $payload + [
            'role' => 'buyer',
            'otp' => '1234',
        ])->assertOk()
            ->assertJsonPath('data.role', 'buyer');
        $this->assertAuthenticated();
    }

    public function test_existing_local_phone_lengths_are_supported_by_login(): void
    {
        $this->app['env'] = 'development';
        User::create([
            'name' => 'Short local number',
            'email' => 'short-number@example.com',
            'password' => 'StrongPassword123',
            'country_code' => '+91',
            'phone' => '12345678',
            'role' => 1,
        ]);
        User::create([
            'name' => 'Long local number',
            'email' => 'long-number@example.com',
            'password' => 'StrongPassword123',
            'country_code' => '+92',
            'phone' => '1234567890123',
            'role' => 2,
            'is_active' => true,
        ]);

        $this->postJson('/login/otp/send', [
            'country_code' => '+91',
            'phone' => '12345678',
            'password' => 'StrongPassword123',
        ])->assertOk()->assertJsonPath('data.role', 'buyer');

        $this->postJson('/login/otp/send', [
            'country_code' => '+92',
            'phone' => '1234567890123',
        ])->assertOk()->assertJsonPath('data.role', 'seller');
    }

    public function test_phone_migration_strips_only_the_stored_country_prefix(): void
    {
        User::create([
            'name' => 'Prefixed phone',
            'email' => 'prefixed-phone@example.com',
            'password' => 'StrongPassword123',
            'country_code' => '+91',
            'phone' => '+919876543210',
            'role' => 1,
        ]);
        User::create([
            'name' => 'Already local',
            'email' => 'local-phone@example.com',
            'password' => 'StrongPassword123',
            'country_code' => '+92',
            'phone' => '3012345678',
            'role' => 1,
        ]);

        $migration = require database_path('migrations/2026_12_06_000000_normalize_user_phone_numbers.php');
        $migration->up();

        $this->assertDatabaseHas('users', [
            'email' => 'prefixed-phone@example.com',
            'phone' => '9876543210',
        ]);
        $this->assertDatabaseHas('users', [
            'email' => 'local-phone@example.com',
            'phone' => '3012345678',
        ]);

        $migration->down();

        $this->assertDatabaseHas('users', [
            'email' => 'prefixed-phone@example.com',
            'phone' => '+919876543210',
        ]);
    }
}
