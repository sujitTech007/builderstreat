<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\BuyerRegisteredMail;
use App\Mail\SellerRegisteredMail;
use App\Models\Admin;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UnifiedAuthController extends Controller
{
    private const DEVELOPMENT_OTP = '1234';

    public function showLoginForm()
    {
        return view('auth.login');
    }

    public function showRegistrationForm()
    {
        return view('auth.register', [
            'selectedRole' => request()->query('role'),
        ]);
    }

    public function register(Request $request, ?string $registrationRole = null): JsonResponse
    {
        $roleInput = $registrationRole ?? $request->input('role');
        $role = match ((string) $roleInput) {
            'buyer', '1' => 'buyer',
            'seller', '2' => 'seller',
            default => $roleInput,
        };
        $request->merge(['role' => $role]);

        $seller = $role === 'seller';
        $validator = Validator::make($request->all(), [
            'role' => ['required', Rule::in(['buyer', 'seller'])],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'country_code' => ['required', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => [
                'required',
                'string',
                'regex:/^[0-9]{7,13}$/',
                Rule::unique('users', 'phone')->where(
                    fn ($query) => $query->where('country_code', $request->input('country_code'))
                ),
            ],
            'password' => $seller
                ? ['nullable', 'string', 'min:10', 'confirmed']
                : ['required', 'string', 'min:10', 'confirmed'],
            'company_name' => [$seller ? 'required' : 'nullable', 'string', 'max:255'],
            'document' => [$seller ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed.', 422, $validator->errors()->toArray());
        }

        $validated = $validator->validated();
        $documentPath = null;
        if ($request->hasFile('document')) {
            $document = $request->file('document');
            $filename = Str::uuid().'.'.$document->getClientOriginalExtension();
            File::ensureDirectoryExists(public_path('assets/images'));
            $document->move(public_path('assets/images'), $filename);
            $documentPath = 'assets/images/'.$filename;
        }

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'country_code' => $validated['country_code'],
            'phone' => $validated['phone'],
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
                ? new SellerRegisteredMail($user)
                : new BuyerRegisteredMail($user));
        } catch (TransportExceptionInterface $exception) {
            report($exception);
            $emailNotificationSent = false;
        }

        if ($seller) {
            return $this->success([
                'role' => $role,
                'approval_required' => true,
                'email_notification_sent' => $emailNotificationSent,
            ], $emailNotificationSent
                ? 'Seller registration submitted. Your account must be approved before login.'
                : 'Seller registration submitted, but the confirmation email could not be sent. Your account must be approved before login.',
                201);
        }

        $otpError = $this->dispatchOtp($user->country_code.$user->phone);
        if ($otpError !== null) {
            return $this->error(
                'Registration succeeded, but the verification code could not be sent.',
                503,
                ['verification' => [$otpError]]
            );
        }

        $request->session()->put('pending_registration_user_id', $user->id);

        return $this->success([
            'user_id' => $user->id,
            'role' => $role,
            'verification_required' => true,
            'email_notification_sent' => $emailNotificationSent,
        ], $this->otpSentMessage('Registration successful.'), 201);
    }

    public function verifyRegistration(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'otp' => ['required', 'regex:/\A(?:[0-9]{4}|[0-9]{6})\z/'],
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed.', 422, $validator->errors()->toArray());
        }

        $user = User::findOrFail($request->integer('user_id'));
        if ((int) $request->session()->get('pending_registration_user_id') !== (int) $user->id) {
            return $this->error('No matching phone verification is in progress.', 403);
        }
        if (! $user->isBuyer()) {
            return $this->error('This registration does not require phone verification.', 422);
        }
        if (! $this->isDevelopmentOtp((string) $request->input('otp'))) {
            $failure = $this->verifyRemoteOtp(
                $user->country_code.$user->phone,
                (string) $request->input('otp')
            );
            if ($failure !== null) {
                return $this->error($failure, 422, ['otp' => [$failure]]);
            }
        }

        Auth::login($user);
        $request->session()->forget('pending_registration_user_id');
        $request->session()->regenerate();

        return $this->success([
            'redirect' => route('buyer.dashboard'),
        ], 'Phone number verified and registration completed successfully.');
    }

    public function sendOtp(Request $request, ?string $loginRole = null): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'country_code' => ['required', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{7,13}$/'],
            'password' => ['nullable', 'string'],
            'role' => ['nullable', Rule::in(['buyer', 'seller'])],
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed.', 422, $validator->errors()->toArray());
        }

        $role = $loginRole ?? $request->input('role');
        $accounts = $this->accountsForPhone(
            $request->input('country_code'),
            $request->input('phone'),
            $role
        );
        if ($accounts->isEmpty()) {
            return $this->error('No account was found for this phone number.', 404);
        }
        if ($accounts->count() > 1) {
            return $this->ambiguousAccountError($accounts);
        }

        $user = $accounts->first();
        if ($user->isBuyer() && (
            ! $request->filled('password')
            || ! Hash::check((string) $request->input('password'), (string) $user->password)
        )) {
            return $this->error('The supplied login details are invalid.', 401);
        }
        if ($user->isSeller() && ! $user->is_active) {
            return $this->error('Your seller account has not been approved.', 403);
        }

        $otpError = $this->dispatchOtp($user->country_code.$user->phone);
        if ($otpError !== null) {
            return $this->error('Unable to send a verification code. Please try again later.', 503);
        }

        $request->session()->put('pending_login_user_id', $user->id);

        return $this->success([
            'role' => $user->isBuyer() ? 'buyer' : 'seller',
            'verification_required' => true,
        ], $this->otpSentMessage(''));
    }

    public function verifyLogin(Request $request, ?string $loginRole = null): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'country_code' => ['required', 'string', 'regex:/^\+[1-9][0-9]{0,2}$/'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{7,13}$/'],
            'otp' => ['required', 'regex:/\A(?:[0-9]{4}|[0-9]{6})\z/'],
            'role' => ['nullable', Rule::in(['buyer', 'seller'])],
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed.', 422, $validator->errors()->toArray());
        }

        $accounts = $this->accountsForPhone(
            $request->input('country_code'),
            $request->input('phone'),
            $loginRole ?? $request->input('role')
        );
        if ($accounts->isEmpty()) {
            return $this->error('No account was found for this phone number.', 404);
        }
        if ($accounts->count() > 1) {
            return $this->ambiguousAccountError($accounts);
        }

        $user = $accounts->first();
        if ((int) $request->session()->get('pending_login_user_id') !== (int) $user->id) {
            return $this->error('Request a verification code before submitting it.', 401);
        }
        if ($user->isSeller() && ! $user->is_active) {
            return $this->error('Your seller account has not been approved.', 403);
        }
        if (! $this->isDevelopmentOtp((string) $request->input('otp'))) {
            $failure = $this->verifyRemoteOtp(
                $user->country_code.$user->phone,
                (string) $request->input('otp')
            );
            if ($failure !== null) {
                return $this->error($failure, 422, ['otp' => [$failure]]);
            }
        }

        Auth::login($user);
        $request->session()->forget('pending_login_user_id');
        $request->session()->regenerate();

        return $this->success([
            'role' => $user->isBuyer() ? 'buyer' : 'seller',
            'redirect' => $user->isBuyer() ? route('buyer.dashboard') : route('seller.dashboard'),
        ], 'Login successful.');
    }

    private function accountsForPhone(string $countryCode, string $phone, ?string $role)
    {
        $query = User::where('country_code', $countryCode)->where('phone', $phone);
        if ($role !== null) {
            $query->where('role', $role === 'buyer' ? 1 : 2);
        }

        return $query->orderBy('id')->get();
    }

    private function ambiguousAccountError($accounts): JsonResponse
    {
        $roles = $accounts->map(fn (User $user) => $user->isBuyer() ? 'buyer' : 'seller')->unique()->values();
        if ($roles->count() > 1) {
            return $this->error(
                'More than one account uses this number. Select the account type to continue.',
                409,
                ['role' => ['Please choose Buyer or Seller.']],
                ['role_required' => true, 'available_roles' => $roles]
            );
        }

        return $this->error(
            'Multiple accounts use this number and cannot be distinguished. Please contact support.',
            409
        );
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

        try {
            $response = Http::asForm()->withBasicAuth($sid, $token)->post(
                "https://verify.twilio.com/v2/Services/{$service}/Verifications",
                ['To' => $phone, 'Channel' => 'sms']
            );
        } catch (ConnectionException $exception) {
            report($exception);
            return 'The SMS provider could not be reached.';
        }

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

        try {
            $response = Http::asForm()->withBasicAuth($sid, $token)->post(
                "https://verify.twilio.com/v2/Services/{$service}/VerificationCheck",
                ['To' => $phone, 'Code' => $otp]
            );
        } catch (ConnectionException $exception) {
            report($exception);
            return 'The SMS provider could not be reached.';
        }

        if ($response->successful() && $response->json('status') === 'approved') {
            return null;
        }

        return 'The verification code is invalid or expired.';
    }

    private function isDevelopmentOtp(string $otp): bool
    {
        return app()->environment(['local', 'development'])
            && hash_equals(self::DEVELOPMENT_OTP, $otp);
    }

    private function otpSentMessage(string $prefix): string
    {
        $message = app()->environment(['local', 'development'])
            ? 'Development OTP: '.self::DEVELOPMENT_OTP
            : 'A verification code has been sent.';

        return $prefix !== '' ? $prefix.' '.$message : $message;
    }

    private function success(array $data, string $message, int $status = 200): JsonResponse
    {
        return response()->json([
            'status' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    private function error(
        string $message,
        int $status,
        array $errors = [],
        array $data = []
    ): JsonResponse {
        $response = [
            'status' => false,
            'message' => $message,
            'errors' => $errors ?: (object) [],
        ];
        if ($data !== []) {
            $response['data'] = $data;
        }

        return response()->json($response, $status);
    }
}
