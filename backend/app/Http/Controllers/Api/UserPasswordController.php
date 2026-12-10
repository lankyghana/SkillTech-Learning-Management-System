<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AdminPassword;
use App\Support\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Lets the signed-in person change their own password. The route has no user in it and the
 * controller reads none from the request: the account is always the one that owns the token.
 */
class UserPasswordController extends Controller
{
    public function update(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            // The same rules as a reset, so a password accepted in one place is accepted in the other.
            'password' => ['required', 'string', 'confirmed', 'min:8', 'max:255', 'regex:/[A-Za-z]/', 'regex:/\d/', 'different:current_password'],
        ]);

        /** @var User $signedIn */
        $signedIn = $request->user();
        $current = $signedIn->currentAccessToken();

        DB::transaction(function () use ($signedIn, $current, $validated) {
            // Two requests arriving together are handled one after the other, against the stored password.
            $user = User::query()->whereKey($signedIn->getKey())->lockForUpdate()->firstOrFail();

            // A wrong current password is a 422 on that field. A 401 would sign the person out of the app.
            if (! Hash::check($validated['current_password'], (string) $user->password)) {
                throw ValidationException::withMessages(['current_password' => ['Your current password is not correct.']]);
            }

            // Only said once the person has proved who they are.
            $weakness = $user->isAdmin() ? AdminPassword::weakness($validated['password'], (string) $user->email) : null;
            if ($weakness !== null) {
                throw ValidationException::withMessages(['password' => [$weakness]]);
            }

            $user->forceFill(['password' => Hash::make($validated['password']), 'remember_token' => null])->save();

            // Other devices, and anyone who had the old password, are signed out. This session stays.
            $user->tokens()
                ->when($current instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($current->getKey()))
                ->delete();

            if ($user->isAdmin()) {
                AuditTrail::record('admin.password_changed', $user, $user);
            }
        });

        return response()->json(['message' => 'Your password has been changed.']);
    }
}
