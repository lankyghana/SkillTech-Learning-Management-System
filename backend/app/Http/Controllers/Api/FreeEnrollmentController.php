<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentIntent;
use App\Models\User;
use App\Services\FreeEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A student enrols in a course marked free, with no payment.
 *
 * Like the payment routes this is reached by a student who has no session yet: they hold an
 * enrolment intent from registering or signing in. The intent names the student. No session is
 * created here (that is what a confirmed payment does); the student signs in afterwards.
 */
class FreeEnrollmentController extends Controller
{
    public function store(Request $request, FreeEnrollment $freeEnrollment): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => 'required|uuid|exists:courses,id',
            'enrollment_intent_id' => 'nullable|uuid',
            'discount_code' => 'nullable|string|max:60',
        ]);

        $signedIn = $request->user('sanctum');
        $intentId = $validated['enrollment_intent_id'] ?? null;

        if ($intentId !== null) {
            $ownerId = EnrollmentIntent::query()->whereKey($intentId)->value('user_id');
            if ($ownerId === null) {
                return response()->json(['message' => 'That enrolment could not be found.', 'code' => 'INTENT_NOT_FOUND'], 404);
            }
            // A signed-in caller may only act on their own enrolment.
            if ($signedIn && (int) $signedIn->id !== (int) $ownerId) {
                return response()->json(['message' => 'This enrolment belongs to a different account.', 'code' => 'ACCOUNT_MISMATCH'], 403);
            }
            $student = User::query()->find($ownerId);
        } else {
            $student = $signedIn;
        }

        if (! $student) {
            return response()->json(['message' => 'Sign in to enrol in this course.'], 401);
        }

        // A refusal (Refused) renders itself, with its status and code.
        $result = $freeEnrollment->enrol($student, $validated['course_id'], $intentId, $validated['discount_code'] ?? null);

        return response()->json([
            'enrollment_id' => $result['enrollment_id'],
            'course' => [
                'id' => (string) $result['course']->id,
                'start_date' => $result['course']->start_date ? $result['course']->start_date->toISOString() : null,
            ],
        ], $result['created'] ? 201 : 200);
    }
}
