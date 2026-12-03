<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ProfileCompletionService;
use App\Mail\ForgotPasswordMail;
use App\Mail\RegisterOtpMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private ProfileCompletionService $profileCompletion) {}

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'unique:users',
                'regex:/^[a-zA-Z0-9._%+-]+@gmail\.com$/i',
            ],
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:20',
            'gender' => 'nullable|in:male,female,other',
            'dob' => 'nullable|date',
            'religion' => 'nullable|string',
            'mother_tongue' => 'nullable|string',
            'community' => 'nullable|string',
            'profile_for' => 'nullable|string',
            'city' => 'nullable|string',
            'state' => 'nullable|string',
            'smoking_status' => 'nullable|in:yes,no',
            'drinking_status' => 'nullable|in:yes,no',
            'disability' => 'nullable|in:yes,no',
        ], [
            'email.regex' => 'Only @gmail.com email addresses are allowed.',
            'email.unique' => 'This Gmail address is already registered. Please login instead.',
        ]);

        $normalizedEmail = strtolower(trim($data['email']));

        $user = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $normalizedEmail) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $normalizedEmail,
                'email_verified_at' => now(),
                'password' => $data['password'],
                'phone' => $data['phone'] ?? null,
                'gender' => $data['gender'] ?? null,
                'dob' => $data['dob'] ?? null,
                'role' => 'member',
                'credits' => 0,
                'contact_quota' => 0,
                'message_quota' => 0,
            ]);

            $age = !empty($data['dob']) ? \Carbon\Carbon::parse($data['dob'])->age : null;

            $seq = 10000 + $user->id;
            $displayId = 'DM00' . $seq;
            while (\App\Models\MemberProfile::where('display_id', $displayId)->exists()) {
                $seq++;
                $displayId = 'DM00' . $seq;
            }

            // Create basic profile
            $user->profile()->create([
                'display_id' => $displayId,
                'religion' => $data['religion'] ?? null,
                'community' => $data['community'] ?? null,
                'mother_tongue' => $data['mother_tongue'] ?? null,
                'city' => $data['city'] ?? null,
                'state' => $data['state'] ?? null,
                'country' => 'India',
                'age' => $age,
                'smoking_status' => $data['smoking_status'] ?? 'no',
                'drinking_status' => $data['drinking_status'] ?? 'no',
                'disability' => $data['disability'] ?? 'no',
            ]);

            // Auto verify email since OTP is removed
            $user->update(['email_verified_at' => now()]);

            return $user;
        });

        Cache::forget('reg_otp:' . $normalizedEmail);
        Cache::forget('reg_otp_verified:' . $normalizedEmail);

        $token = $user->createToken('auth-token')->plainTextToken;

        return response()->json([
            'message' => 'Registration successful.',
            'user_id' => $user->id,
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'is_profile_completed' => false,
            ]
        ], 201);
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'otp' => 'required|string|size:6',
        ]);

        $otpKey = 'otp|' . $request->user_id . '|' . $request->ip();
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($otpKey, 5)) {
            $seconds = \Illuminate\Support\Facades\RateLimiter::availableIn($otpKey);
            return response()->json([
                'message' => "Too many invalid OTP attempts. Please try again in {$seconds} seconds.",
            ], 429);
        }

        $user = User::findOrFail($request->user_id);

        if ($user->otp !== $request->otp || $user->otp_expires_at?->isPast()) {
            \Illuminate\Support\Facades\RateLimiter::hit($otpKey, 900);
            return response()->json(['message' => 'Invalid or expired OTP'], 422);
        }

        \Illuminate\Support\Facades\RateLimiter::clear($otpKey);
        $user->update(['otp' => null, 'otp_expires_at' => null, 'email_verified_at' => now()]);
        Cache::forget('reg_otp:' . $normalizedEmail);
        Cache::forget('reg_otp_verified:' . $normalizedEmail);

        $token = $user->createToken('auth-token')->plainTextToken;

        $isProfileCompleted = $this->profileCompletion->isEssentiallyComplete($user);

        return response()->json([
            'message' => 'OTP verified successfully',
            'token' => $token,
            'user' => array_merge($user->only('id', 'name', 'email', 'role'), [
                'is_profile_completed' => (bool)$isProfileCompleted
            ]),
        ]);
    }

    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string|max:255',
            'password' => 'required|string|max:255',
        ]);

        $throttleKey = strtolower(trim($request->login)) . '|' . $request->ip();
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = \Illuminate\Support\Facades\RateLimiter::availableIn($throttleKey);
            return response()->json([
                'message' => "Too many login attempts. Account locked for {$seconds} seconds.",
            ], 429);
        }

        $user = User::where('email', $request->login)
            ->orWhere('phone', $request->login)
            ->orWhereHas('profile', fn($q) => $q->where('display_id', $request->login))
            ->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            \Illuminate\Support\Facades\RateLimiter::hit($throttleKey, 900);
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        \Illuminate\Support\Facades\RateLimiter::clear($throttleKey);

        $token = $user->createToken('auth-token')->plainTextToken;

        $isProfileCompleted = $this->profileCompletion->isEssentiallyComplete($user);

        return response()->json([
            'message' => 'Login successful',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'profile_id' => $user->profile?->display_id,
                'is_profile_completed' => (bool)$isProfileCompleted,
            ],
        ]);
    }

    public function google(Request $request)
    {
        $data = $request->validate([
            'credential' => 'required|string',
        ]);

        $clientId = (string) config('services.google.client_id');
        if ($clientId === '') {
            return response()->json([
                'message' => 'Google sign-in is not configured on the server.',
            ], 503);
        }

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(10)->get(
                'https://oauth2.googleapis.com/tokeninfo',
                ['id_token' => $data['credential']]
            );
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Could not verify your Google account. Please try again.',
            ], 502);
        }

        if (!$response->ok()) {
            return response()->json(['message' => 'Invalid Google credential.'], 401);
        }

        $payload = $response->json();
        $aud = (string) ($payload['aud'] ?? '');
        $iss = (string) ($payload['iss'] ?? '');
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $emailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $validIssuer = in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true);

        if (!$validIssuer || !hash_equals($clientId, $aud) || !$emailVerified || $email === '') {
            return response()->json(['message' => 'Invalid Google credential.'], 401);
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();

        if (!$user) {
            return response()->json([
                'message' => 'This Google account is not registered. Please register first.',
            ], 403);
        }

        if (!$user->email_verified_at) {
            $user->update(['email_verified_at' => now()]);
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        $isProfileCompleted = $this->profileCompletion->isEssentiallyComplete($user);

        return response()->json([
            'message' => 'Login successful',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'profile_id' => $user->profile?->display_id,
                'is_profile_completed' => (bool) $isProfileCompleted,
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logged out']);
    }

    public function me(Request $request)
    {
        $user = $request->user()->load('profile.gallery', 'profile.familyDetail', 'profile.partnerPreference', 'activeSubscription.plan');
        return new \App\Http\Resources\MemberResource($user);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required_without:phone|email|exists:users,email',
            'phone' => 'required_without:email|string|exists:users,phone',
        ]);

        $user = $request->email
            ? User::where('email', $request->email)->first()
            : User::where('phone', $request->phone)->first();

        // Generate OTP
        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $user->update(['otp' => $otp, 'otp_expires_at' => now()->addMinutes(10)]);

        // Send OTP via email (uses Admin SMTP settings if configured, else .env)
        if ($request->email) {
            $dispatch = \App\Services\MailDispatchService::sendOtp(
                $user->email,
                new ForgotPasswordMail($user, $otp),
                $user->id
            );

            return response()->json([
                'message' => $dispatch['queued']
                    ? 'OTP queued due to mail traffic. A support fallback ticket has been raised automatically.'
                    : 'OTP sent successfully.',
                'queued' => $dispatch['queued'],
                'fallback_ticket_raised' => $dispatch['fallback_ticket_raised'],
                'user_id' => $user->id,
            ]);
        }

        return response()->json([
            'message' => 'OTP sent successfully.',
            'user_id' => $user->id,
        ]);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'otp' => 'required|string|size:6',
            'password' => 'required|string|min:8',
        ]);

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        if ($user->otp !== $request->otp || $user->otp_expires_at?->isPast()) {
            return response()->json(['message' => 'Invalid or expired OTP'], 422);
        }

        $user->update([
            'password' => Hash::make($request->password),
            'otp' => null,
            'otp_expires_at' => null,
        ]);

        return response()->json(['message' => 'Password reset successfully.']);
    }

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8|confirmed|different:current_password',
        ]);

        $user = $request->user();
        $lockKey = 'pwd-change-fail:' . $user->id . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($lockKey, 5)) {
            $seconds = RateLimiter::availableIn($lockKey);
            return response()->json([
                'message' => "Too many incorrect password attempts. Please try again in {$seconds} seconds.",
            ], 429);
        }

        if (!Hash::check($request->current_password, $user->password)) {
            RateLimiter::hit($lockKey, 900);
            $remaining = max(0, 5 - RateLimiter::attempts($lockKey));
            return response()->json([
                'message' => $remaining > 0
                    ? "Current password is incorrect. {$remaining} attempt(s) remaining."
                    : 'Too many incorrect password attempts. Locked for 15 minutes.',
            ], $remaining > 0 ? 422 : 429);
        }

        RateLimiter::clear($lockKey);
        $user->update(['password' => Hash::make($request->new_password)]);

        $currentTokenId = $user->currentAccessToken()?->id;
        if ($currentTokenId) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        return response()->json(['message' => 'Password changed successfully.']);
    }

    public function checkEmail(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $email = strtolower(trim($request->email));
        $isGmail = (bool) preg_match('/^[a-zA-Z0-9._%+-]+@gmail\.com$/i', $email);
        $exists = User::whereRaw('LOWER(email) = ?', [$email])->exists();
        return response()->json([
            'available' => !$exists,
            'is_gmail' => $isGmail,
        ]);
    }

    public function sendRegisterOtp(Request $request)
    {
        $request->validate([
            'email' => [
                'required',
                'email',
                'regex:/^[a-zA-Z0-9._%+-]+@gmail\.com$/i',
            ],
        ], [
            'email.regex' => 'Only @gmail.com email addresses are allowed.',
        ]);

        $email = strtolower(trim($request->email));
        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return response()->json([
                'message' => 'This Gmail address is already registered. Please login instead.',
            ], 422);
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put('reg_otp:' . $email, $otp, now()->addMinutes(10));
        Cache::forget('reg_otp_verified:' . $email);

        $dispatch = \App\Services\MailDispatchService::sendOtp(
            $email,
            new RegisterOtpMail($email, $otp),
            null
        );

        return response()->json([
            'message' => $dispatch['queued']
                ? 'OTP queued due to mail traffic. A support fallback ticket has been raised automatically.'
                : 'Verification OTP sent to your Gmail address.',
            'queued' => $dispatch['queued'],
            'fallback_ticket_raised' => $dispatch['fallback_ticket_raised'],
        ]);
    }

    public function verifyRegisterOtp(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email', 'regex:/^[a-zA-Z0-9._%+-]+@gmail\.com$/i'],
            'otp' => 'required|string|size:6',
        ]);

        $email = strtolower(trim($request->email));
        $lockKey = 'reg-otp-fail:' . $email . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($lockKey, 5)) {
            $seconds = RateLimiter::availableIn($lockKey);
            return response()->json([
                'message' => "Too many incorrect OTP attempts. Try again in {$seconds} seconds.",
            ], 429);
        }

        $cachedOtp = Cache::get('reg_otp:' . $email);
        if (!$cachedOtp || !hash_equals((string) $cachedOtp, (string) $request->otp)) {
            RateLimiter::hit($lockKey, 900);
            return response()->json(['message' => 'Invalid or expired OTP.'], 422);
        }

        RateLimiter::clear($lockKey);
        Cache::put('reg_otp_verified:' . $email, true, now()->addMinutes(30));

        return response()->json([
            'verified' => true,
            'message' => 'Gmail verified successfully!',
        ]);
    }
}
