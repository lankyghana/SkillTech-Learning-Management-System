<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentIntent;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\EmailKey;
use App\Support\EmailVerification;
use App\Support\LoginThrottle;
use App\Support\SignInSession;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $validated = $request->validate([
            'full_name' => 'sometimes|string|max:255',
            'name' => 'sometimes|string|max:255',
            'email' => 'required|email|unique:users',
            'phone' => 'required|string|max:30',
            'password' => ['required', 'string', 'min:8', 'regex:/[A-Za-z]/', 'regex:/\d/'],
        ]);

        $fullName = $validated['full_name'] ?? $validated['name'] ?? null;
        if (! $fullName) {
            throw ValidationException::withMessages([
                'full_name' => ['Full name is required.'],
            ]);
        }

        // Public registration always creates student accounts. Instructor/admin roles are assigned
        // by an existing admin, or with `php artisan app:bootstrap-admin` for the first one.
        $role = 'student';
        $isStudent = true;

        $user = DB::transaction(function () use ($validated, $fullName, $role, $isStudent) {
            $user = User::create([
                'name' => $fullName,
                'full_name' => $fullName,
                'email' => $validated['email'],
                'phone' => $validated['phone'],
                'password' => Hash::make($validated['password']),
                'role' => $role,
                'status' => $isStudent ? 'pending' : 'active',
                'has_active_enrollment' => $isStudent ? false : true,
            ]);

            // The person registering is both the actor and the subject.
            AuditTrail::log('user.registered', $user, 'user', $user->id, after: $user->only(['name', 'email', 'role', 'status']), subject: $user);

            return $user;
        });

        $nextStep = $user->isStudent() ? 'select-course' : 'login';

        $intent = null;
        if ($user->isStudent()) {
            $intent = EnrollmentIntent::create([
                'user_id' => $user->id,
                'state' => 'awaiting_course',
            ]);
        }

        // Sent after the response, so a slow or broken mail server cannot fail the registration.
        $verification = EmailVerification::available();
        if ($verification) {
            defer(fn () => EmailVerification::send($user));
        }

        // Authoritative flow: account is incomplete until course selection + verified payment.
        // Do not issue auth tokens on registration.
        return response()->json([
            'enrollment_intent_id' => $intent ? (string) $intent->id : null,
            'next_step' => $nextStep,
            'email_verification' => $verification ? 'requested' : 'unavailable',
        ], 201);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|string|email|max:255',
            'password' => 'required|string',
            'login_as' => 'required|string|in:student,instructor,admin',
        ]);

        $wait = LoginThrottle::attempt((string) $request->email, (string) $request->ip());

        if ($wait !== null) {
            $minutes = (int) ceil($wait / 60);

            return response()->json([
                'message' => 'Too many sign-in attempts. Try again in ' . $minutes . ' ' . Str::plural('minute', $minutes) . ', or reset your password.',
                'code' => 'TOO_MANY_ATTEMPTS',
                'retry_after' => $wait,
            ], 429)->header('Retry-After', (string) $wait);
        }

        $user = User::where('email', $request->email)->first();

        // The database also finds an account by other spellings, such as added accents. Those
        // would be counted separately by the limits above, so they never reach the password.
        if ($user && ! EmailKey::matches((string) $request->email, (string) $user->email)) {
            $user = null;
        }

        if (! $user) {
            // The same work as checking a password, so response time does not show whether the account exists.
            Hash::make((string) $request->password);
        }

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json([
                'message' => 'Invalid credentials',
            ], 401);
        }

        LoginThrottle::succeeded((string) $request->email, (string) $request->ip());

        // Checked after the password, so account state is only disclosed to its owner.
        if ($user->isAccountRestricted()) {
            return response()->json([
                'message' => 'This account is restricted. Please contact an administrator.',
                'code' => 'ACCOUNT_RESTRICTED',
            ], 403);
        }

        // HARD STOP ON ROLE MISMATCH (before any token issuance)
        if ((string) $request->login_as !== (string) $user->role) {
            return response()->json([
                'code' => 'ROLE_MISMATCH',
                'message' => 'This account is not registered as a ' . (string) $request->login_as,
                'login_as' => (string) $request->login_as,
                'actual_role' => (string) $user->role,
            ], 403);
        }

        if ($user->isStudent()) {
            $status = (string) ($user->status ?? 'active');
            $hasActiveEnrollment = (bool) ($user->has_active_enrollment ?? false);

            if ($status === 'pending' || ! $hasActiveEnrollment) {
                $intent = EnrollmentIntent::query()
                    ->where('user_id', $user->id)
                    ->whereIn('state', ['awaiting_course', 'awaiting_payment'])
                    ->latest('created_at')
                    ->first();

                if (! $intent) {
                    $intent = EnrollmentIntent::create([
                        'user_id' => $user->id,
                        'state' => 'awaiting_course',
                    ]);
                }

                return response()->json([
                    'message' => 'Continue enrollment to activate your account',
                    'next_step' => 'select-course',
                    'enrollment_intent_id' => (string) $intent->id,
                ], 200);
            }
        }

        $token = SignInSession::issue($user);

        if ($token === null) {
            if ($user->fresh()?->isAccountRestricted()) {
                return response()->json([
                    'message' => 'This account is restricted. Please contact an administrator.',
                    'code' => 'ACCOUNT_RESTRICTED',
                ], 403);
            }

            return response()->json([
                'message' => 'Your account changed while you were signing in. Please sign in again.',
                'code' => 'ACCOUNT_CHANGED',
            ], 409);
        }

        return response()->json([
            'user' => $user,
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully']);
    }

    public function user(Request $request)
    {
        return response()->json($request->user());
    }

    public function checkAdmin()
    {
        return response()->json(['exists' => User::where('role', 'admin')->exists()]);
    }
}
