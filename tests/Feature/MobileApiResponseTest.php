<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class MobileApiResponseTest extends TestCase
{
    public function test_buyer_endpoints_require_a_bearer_token(): void
    {
        $this->getJson('/api/v1/buyer/dashboard')
            ->assertUnauthorized()
            ->assertJson([
                'status' => false,
                'message' => 'A valid bearer token is required.',
            ])
            ->assertJsonStructure(['status', 'message', 'errors']);
    }

    public function test_validation_errors_use_the_standard_api_response(): void
    {
        $this->postJson('/api/v1/contact-messages', [])
            ->assertUnprocessable()
            ->assertJson([
                'status' => false,
                'message' => 'Validation failed.',
            ])
            ->assertJsonStructure(['status', 'message', 'errors' => ['name', 'email', 'message']]);
    }

    public function test_shared_registration_requires_a_buyer_or_seller_role(): void
    {
        $this->postJson('/api/v1/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonPath('status', false)
            ->assertJsonPath('errors.role.0', 'The role field is required.');
    }

    public function test_unknown_api_routes_use_the_standard_not_found_response(): void
    {
        $this->getJson('/api/v1/unknown')
            ->assertNotFound()
            ->assertJsonStructure(['status', 'message', 'errors']);
    }

    public function test_mobile_api_token_migration_creates_the_token_store(): void
    {
        $migration = require database_path('migrations/2026_12_04_000000_create_mobile_api_tokens_table.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumns('mobile_api_tokens', [
            'tokenable_type',
            'tokenable_id',
            'token_hash',
            'last_used_at',
            'expires_at',
        ]));

        $migration->down();
    }

    public function test_database_cache_migration_creates_throttle_storage_tables(): void
    {
        $migration = require database_path('migrations/2026_12_05_000000_create_database_cache_tables.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumns('cache', ['key', 'value', 'expiration']));
        $this->assertTrue(Schema::hasColumns('cache_locks', ['key', 'owner', 'expiration']));

        $migration->down();
    }

    public function test_seller_registration_accepts_raw_json_with_base64_document(): void
    {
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
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });

        Mail::fake();
        $documentPath = null;

        try {
            $payload = [
                'role' => 'seller',
                'name' => 'JSON API Seller',
                'email' => 'json-api-seller@example.com',
                'country_code' => '+1',
                'phone' => '5551234567',
                'company_name' => 'Example Supply',
                'document_base64' => base64_encode("%PDF-1.4\n%%EOF"),
            ];

            $this->postJson('/api/v1/auth/register', array_merge($payload, [
                'document_base64' => 'not-valid-base64!',
            ]))->assertUnprocessable()
                ->assertJsonPath('status', false)
                ->assertJsonStructure(['errors' => ['document_base64']]);

            $response = $this->postJson('/api/v1/auth/register', $payload)
                ->assertCreated()
                ->assertJsonPath('status', true)
                ->assertJsonPath('data.approval_required', true);

            $documentPath = $response->json('data.user.document');
            $this->assertNotEmpty($documentPath);
            $this->assertFileExists(public_path($documentPath));
            $this->assertDatabaseHas('users', [
                'email' => 'json-api-seller@example.com',
                'document' => $documentPath,
            ]);
        } finally {
            if ($documentPath !== null && is_file(public_path($documentPath))) {
                unlink(public_path($documentPath));
            }
            Schema::dropIfExists('admins');
            Schema::dropIfExists('users');
        }
    }

    public function test_development_buyer_login_accepts_static_otp_1234(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('phone')->nullable();
            $table->string('country_code')->nullable();
            $table->unsignedTinyInteger('role')->default(1);
            $table->string('company_name')->nullable();
            $table->string('document')->nullable();
            $table->string('profile_image')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        $tokenMigration = require database_path('migrations/2026_12_04_000000_create_mobile_api_tokens_table.php');
        $tokenMigration->up();
        $this->app['env'] = 'development';
        $rateLimitKey = 'otp-resend:'.hash('sha256', '+91|9876543210');
        RateLimiter::clear($rateLimitKey);

        try {
            User::create([
                'name' => 'API Test Buyer',
                'email' => 'api-test-buyer@example.com',
                'password' => 'StrongPassword123',
                'phone' => '9876543210',
                'country_code' => '+91',
                'role' => 1,
                'is_active' => true,
            ]);

            $this->postJson('/api/v1/auth/otp/send', [
                'country_code' => '+91',
                'phone' => '9876543210',
                'password' => 'StrongPassword123',
            ])->assertOk()
                ->assertJsonPath('data.role', 'buyer');

            $this->postJson('/api/v1/auth/otp/resend', [
                'country_code' => '+91',
                'phone' => '9876543210',
            ])->assertUnauthorized()
                ->assertJsonPath('message', 'The supplied login details are invalid.');

            $this->postJson('/api/v1/auth/otp/resend', [
                'country_code' => '+91',
                'phone' => '9876543210',
                'password' => 'StrongPassword123',
            ])->assertOk()
                ->assertJsonPath('data.role', 'buyer');

            $response = $this->postJson('/api/v1/auth/otp/verify', [
                'country_code' => '+91',
                'phone' => '9876543210',
                'otp' => '1234',
            ]);

            $response->assertOk()
                ->assertJsonPath('status', true)
                ->assertJsonPath('message', 'Login successful.');
            $this->assertNotEmpty($response->json('data.token'));
        } finally {
            RateLimiter::clear($rateLimitKey);
            $tokenMigration->down();
            Schema::dropIfExists('users');
        }
    }

    public function test_buyer_registration_succeeds_when_confirmation_email_delivery_fails(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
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
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });

        $this->app['env'] = 'development';
        Mail::shouldReceive('to')
            ->once()
            ->with('new-buyer@example.com')
            ->andThrow(new TransportException('SMTP unavailable.'));

        try {
            $this->postJson('/api/v1/auth/register', [
                'role' => 'buyer',
                'name' => 'New API Buyer',
                'email' => 'new-buyer@example.com',
                'country_code' => '+91',
                'phone' => '9876543210',
                'password' => 'StrongPassword123',
                'password_confirmation' => 'StrongPassword123',
            ])->assertCreated()
                ->assertJsonPath('status', true)
                ->assertJsonPath('data.email_notification_sent', false)
                ->assertJsonPath('message', 'Registration succeeded, but the confirmation email could not be sent. Development OTP: 1234');

            $this->assertDatabaseHas('users', [
                'email' => 'new-buyer@example.com',
                'phone' => '9876543210',
                'country_code' => '+91',
            ]);
        } finally {
            Schema::dropIfExists('admins');
            Schema::dropIfExists('users');
        }
    }

    public function test_shared_otp_login_requests_role_only_for_ambiguous_numbers(): void
    {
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
        $this->app['env'] = 'development';
        $rateLimitKey = 'otp-resend:'.hash('sha256', '+91|9876543210');
        RateLimiter::clear($rateLimitKey);

        try {
            User::create([
                'name' => 'API Test Buyer',
                'email' => 'ambiguous-buyer@example.com',
                'password' => 'StrongPassword123',
                'phone' => '9876543210',
                'country_code' => '+91',
                'role' => 1,
            ]);
            User::create([
                'name' => 'API Test Seller',
                'email' => 'ambiguous-seller@example.com',
                'password' => 'StrongPassword123',
                'phone' => '9876543210',
                'country_code' => '+91',
                'role' => 2,
                'is_active' => true,
            ]);

            $this->postJson('/api/v1/auth/otp/send', [
                'country_code' => '+91',
                'phone' => '9876543210',
            ])->assertStatus(409)
                ->assertJsonPath('errors.role.0', 'Choose buyer or seller for this phone number.');

            $this->postJson('/api/v1/auth/otp/send', [
                'country_code' => '+91',
                'phone' => '9876543210',
                'role' => 'seller',
            ])->assertOk()
                ->assertJsonPath('data.role', 'seller');

            $resendData = [
                'country_code' => '+91',
                'phone' => '9876543210',
                'role' => 'seller',
            ];
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $this->postJson('/api/v1/auth/otp/resend', $resendData)
                    ->assertOk()
                    ->assertJsonPath('data.role', 'seller')
                    ->assertJsonPath('message', 'Development OTP: 1234');
            }

            $this->postJson('/api/v1/auth/otp/resend', $resendData)
                ->assertTooManyRequests()
                ->assertJsonPath('status', false)
                ->assertJsonPath('message', 'Please wait before requesting another verification code.')
                ->assertJsonStructure(['errors' => ['otp']]);
        } finally {
            RateLimiter::clear($rateLimitKey);
            Schema::dropIfExists('users');
        }
    }

    public function test_otp_resend_reports_sms_provider_connection_failures(): void
    {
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

        $this->app['env'] = 'production';
        config([
            'services.twilio.account_sid' => 'AC-test',
            'services.twilio.auth_token' => 'test-token',
            'services.twilio.verify_sid' => 'VA-test',
        ]);
        Http::fake(function () {
            throw new ConnectionException('Connection timed out.');
        });

        $rateLimitKey = 'otp-resend:'.hash('sha256', '+1|5551234567');
        RateLimiter::clear($rateLimitKey);

        try {
            User::create([
                'name' => 'API Test Seller',
                'email' => 'api-test-seller@example.com',
                'phone' => '5551234567',
                'country_code' => '+1',
                'role' => 2,
                'is_active' => true,
            ]);

            $this->postJson('/api/v1/auth/otp/resend', [
                'country_code' => '+1',
                'phone' => '5551234567',
            ])->assertServiceUnavailable()
                ->assertJsonPath('status', false)
                ->assertJsonPath('message', 'Unable to send a verification code. Please try again later.')
                ->assertJsonPath('errors.verification.0', 'The SMS provider could not be reached. Please try again later.');
        } finally {
            RateLimiter::clear($rateLimitKey);
            Schema::dropIfExists('users');
        }
    }
}
