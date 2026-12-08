<?php

namespace App\Http\Controllers\API;

use App\Models\Admin;
use App\Models\ApiToken;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class AuthController extends ApiController
{
    private const DEVELOPMENT_OTP = '1234';

    public function register(Request $request, ?string $role = null): JsonResponse
    {
        $role = $role ?? $request->input('role');
        $request->merge(['role' => $role]);
        $seller = $role === 'seller';

        $validated = $request->validate([
            'role' => ['required', Rule::in(['buyer', 'seller'])],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'country_code' => ['required', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{7,13}$/'],
            'password' => $seller
                ? ['nullable', 'string', 'min:10', 'confirmed']
                : ['required', 'string', 'min:10', 'confirmed'],
            'company_name' => [$seller ? 'required' : 'nullable', 'string', 'max:255'],
            'document' => [$seller ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $seller = $validated['role'] === 'seller';
        $role = $validated['role'];

        if (User::where('country_code', $validated['country_code'])
            ->where('phone', $validated['phone'])->exists()) {
            return $this->error('This phone number is already registered.', 409, [
                'phone' => ['This phone number is already registered.'],
            ]);
        }

        $documentPath = $request->hasFile('document')
            ? $this->storePublicUpload($request->file('document'), 'assets/images')
            : null;

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'],
            'country_code' => $validated['country_code'],
            'password' => $validated['password'] ?? null,
            'role' => $seller ? 2 : 1,
            'company_name' => $validated['company_name'] ?? null,
            'document' => $documentPath,
            'is_active' => 0,
        ]);

        $admin = Admin::query()->first();
        if ($admin) {
            Notification::create([
                'user_id' => $admin->id,
                'connection_id' => '0',
                'message' => 'New '.ucfirst($role).' Registered: '.$user->name.'. Please verify the ID.',
                'is_read' => 1,
            ]);
        }
        $emailNotificationSent = true;
        try {
            Mail::to($user->email)->send($seller
                ? new \App\Mail\SellerRegisteredMail($user)
                : new \App\Mail\BuyerRegisteredMail($user));
        } catch (TransportExceptionInterface $exception) {
            report($exception);
            $emailNotificationSent = false;
        }

        if ($seller) {
            return $this->success([
                'user' => $user,
                'approval_required' => true,
                'email_notification_sent' => $emailNotificationSent,
            ], $emailNotificationSent
                ? 'Registration submitted. Your account must be approved before seller login.'
                : 'Registration submitted, but the confirmation email could not be sent. Your account must be approved before seller login.',
                201);
        }

        $otpResponse = $this->dispatchOtp($user->country_code.$user->phone);
        if ($otpResponse !== null) {
            return $this->error('Registration succeeded, but the verification code could not be sent.', 503, [
                'verification' => [$otpResponse],
            ]);
        }

        return $this->success([
            'user_id' => $user->id,
            'verification_required' => true,
            'email_notification_sent' => $emailNotificationSent,
        ], $emailNotificationSent
            ? $this->otpSentMessage()
            : 'Registration succeeded, but the confirmation email could not be sent. '.$this->otpSentMessage(),
            201);
    }

    public function sendOtp(Request $request, ?string $role = null): JsonResponse
    {
        $validated = $request->validate([
            'country_code' => ['required', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{7,13}$/'],
            'password' => ['nullable', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'role' => ['sometimes', 'nullable', Rule::in(['buyer', 'seller'])],
        ]);

        $role = $role ?? ($validated['role'] ?? null);
        $users = User::where('country_code', $validated['country_code'])
            ->where('phone', $validated['phone'])
            ->whereIn('role', [1, 2]);
        if ($role !== null) {
            $users->where('role', $role === 'buyer' ? 1 : 2);
        }
        $users = $users->get();

        if ($users->isEmpty()) {
            return $this->error('The supplied login details are invalid.', 401);
        }
        if ($users->count() > 1) {
            return $this->ambiguousPhoneError($users);
        }

        $user = $users->first();
        if ($user->isBuyer() && (
            ! $request->filled('password')
            || ! Hash::check((string) $request->input('password'), (string) $user->password)
        )) {
            return $this->error('The supplied login details are invalid.', 401);
        }
        if ($user->isSeller() && ! $user->is_active) {
            return $this->error('Your seller account has not been approved.', 403);
        }

        $sendError = $this->dispatchOtp($user->country_code.$user->phone);
        if ($sendError !== null) {
            return $this->error('Unable to send a verification code. Please try again later.', 503);
        }

        return $this->success([
            'role' => $user->isBuyer() ? 'buyer' : 'seller',
            'verification_required' => true,
        ], $this->otpSentMessage());
    }

    public function verifyOtp(Request $request, ?string $role = null): JsonResponse
    {
        $validated = $request->validate([
            'country_code' => ['required', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{7,13}$/'],
            'otp' => ['required', 'regex:/\A(?:[0-9]{4}|[0-9]{6})\z/'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'role' => ['sometimes', 'nullable', Rule::in(['buyer', 'seller'])],
        ]);

        $role = $role ?? ($validated['role'] ?? null);
        $users = User::where('country_code', $validated['country_code'])
            ->where('phone', $validated['phone'])
            ->whereIn('role', [1, 2]);
        if ($role !== null) {
            $users->where('role', $role === 'buyer' ? 1 : 2);
        }
        $users = $users->get();
        if ($users->isEmpty()) {
            return $this->error('The account could not be found.', 404);
        }
        if ($users->count() > 1) {
            return $this->ambiguousPhoneError($users);
        }

        $user = $users->first();
        if ($user->isSeller() && ! $user->is_active) {
            return $this->error('Your seller account has not been approved.', 403);
        }

        if (! $this->isDevelopmentOtp($validated['otp'])) {
            $failure = $this->verifyRemoteOtp($user->country_code.$user->phone, $validated['otp']);
            if ($failure !== null) {
                return $this->error($failure, 422, ['otp' => [$failure]]);
            }
        }

        $plainTextToken = bin2hex(random_bytes(32));
        ApiToken::create([
            'tokenable_type' => User::class,
            'tokenable_id' => $user->id,
            'name' => $request->input('device_name', 'mobile'),
            'token_hash' => hash('sha256', $plainTextToken),
            'expires_at' => now()->addDays(30),
        ]);

        return $this->success([
            'token' => $plainTextToken,
            'token_type' => 'Bearer',
            'user' => $this->userFields($user),
        ], 'Login successful.');
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->success($this->userFields($user), 'Authenticated user retrieved successfully.');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->attributes->get('api_token')->delete();

        return $this->success((object) [], 'Logged out successfully.');
    }

    private function isDevelopmentOtp(string $otp): bool
    {
        return app()->environment(['local', 'development'])
            && hash_equals(self::DEVELOPMENT_OTP, $otp);
    }

    private function otpSentMessage(): string
    {
        return app()->environment(['local', 'development'])
            ? 'Development OTP: '.self::DEVELOPMENT_OTP
            : 'A verification code has been sent.';
    }

    private function dispatchOtp(string $phone): ?string
    {
        if (app()->environment(['local', 'development'])) {
            return null;
        }

        $sid = config('services.twilio.account_sid');
        $token = config('services.twilio.auth_token');
        $service = config('services.twilio.verify_sid');
        if (! $sid || ! $token || ! $service) {
            return 'SMS verification is not configured.';
        }

        $response = Http::asForm()->withBasicAuth($sid, $token)->post(
            "https://verify.twilio.com/v2/Services/{$service}/Verifications",
            ['To' => $phone, 'Channel' => 'sms']
        );

        return $response->successful() ? null : 'The SMS provider rejected the verification request.';
    }

    private function verifyRemoteOtp(string $phone, string $otp): ?string
    {
        $sid = config('services.twilio.account_sid');
        $token = config('services.twilio.auth_token');
        $service = config('services.twilio.verify_sid');
        if (! $sid || ! $token || ! $service) {
            return 'SMS verification is not configured.';
        }

        $response = Http::asForm()->withBasicAuth($sid, $token)->post(
            "https://verify.twilio.com/v2/Services/{$service}/VerificationCheck",
            ['To' => $phone, 'Code' => $otp]
        );

        if ($response->successful() && $response->json('status') === 'approved') {
            return null;
        }

        return 'The verification code is invalid or expired.';
    }

    private function userFields(User $user): array
    {
        return $user->only([
            'id', 'name', 'email', 'phone', 'country_code', 'role',
            'company_name', 'profile_image', 'is_active',
        ]);
    }

    private function ambiguousPhoneError($users): JsonResponse
    {
        if ($users->pluck('role')->unique()->count() > 1) {
            return $this->error(
                'More than one account uses this number. Retry with the role set to buyer or seller.',
                409,
                ['role' => ['Choose buyer or seller for this phone number.']]
            );
        }

        return $this->error(
            'Multiple accounts use this phone number for the same role. Please contact support.',
            409
        );
    }
}
