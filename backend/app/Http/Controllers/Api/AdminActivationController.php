<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AdminInvitations;
use App\Support\AuditTrail;
use Illuminate\Http\Request;

/** Public: the single-use token from the activation email is the proof of email ownership. */
class AdminActivationController extends Controller
{
    public function accept(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string|max:255',
            'password' => 'required|string|confirmed|min:12|max:255',
        ]);

        if (! AdminInvitations::accept($validated['token'], $validated['password'])) {
            AuditTrail::recordRefusal('admin.activation_refused', null, null);

            return response()->json([
                'message' => 'This activation link is invalid or has expired. Ask an administrator to send a new one.',
                'code' => 'INVALID_ACTIVATION',
            ], 422);
        }

        return response()->json([
            'message' => 'Your administrator account is ready. Sign in with your new password.',
        ]);
    }
}
