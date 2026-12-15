<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminInvitation;
use App\Models\Enrollment;
use App\Models\Restriction;
use App\Models\User;
use App\Support\AccountProtection;
use App\Support\AdminInvitations;
use App\Support\AdminPassword;
use App\Support\Audit\Redactor;
use App\Support\AuditTrail;
use App\Support\EmailVerification;
use App\Support\RoleGrants;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class UserController extends Controller
{
    public function index(Request $request)
    {
        // Only admins can list all users
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $query = User::query();

        // Filter by role if provided
        if ($request->has('role')) {
            $query->where('role', $request->role);
        }

        // Search by name or email
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->latest()->get();

        return response()->json($users);
    }

    public function store(Request $request)
    {
        // Only admins can create users
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        // An administrator is invited, and chooses the password. One sent here is not used.
        $asAdmin = $request->input('role') === 'admin';

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => [$asAdmin ? 'nullable' : 'required', 'string', 'min:8'],
            'role' => ['required', Rule::in(['admin', 'instructor', 'student'])],
            'full_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'bio' => 'nullable|string',
        ]);

        $actor = $request->user();

        [$user, $issued] = AccountProtection::change($actor, function () use ($actor, $validated, $asAdmin) {
            RoleGrants::assertMayGrant($actor, $validated['role']);
            AccountProtection::assertAddressAssignable($validated['email']);

            if ($asAdmin) {
                AdminInvitations::assertDeliverable();
            }

            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($asAdmin ? Str::random(64) : $validated['password']),
                'role' => $asAdmin ? 'student' : $validated['role'],
                'full_name' => $validated['full_name'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'bio' => $validated['bio'] ?? null,
            ] + ($asAdmin ? ['status' => 'pending', 'has_active_enrollment' => false] : []));

            AuditTrail::log(
                'user.created',
                $actor,
                'user',
                $user->id,
                after: $user->only(['name', 'email', 'role', 'status']),
                context: ['administrator_invited' => $asAdmin],
                subject: $user,
            );

            return [$user, $asAdmin ? AdminInvitations::issue($actor, $user) : null];
        });

        return $issued
            ? $this->invitationResponse($user->toArray(), [$issued], 201)
            : response()->json($user, 201);
    }

    public function show(Request $request, string $id)
    {
        // Only admins can view user details
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $user = User::findOrFail($id);

        // Lets the portal leave out actions the protection rules would refuse anyway.
        return response()->json($user->toArray() + ['is_protected' => $user->isProtectedAdmin()]);
    }

    public function update(Request $request, string $id)
    {
        // Only admins can update users
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $user = User::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => 'sometimes|string|min:8',
            'role' => ['sometimes', Rule::in(['admin', 'instructor', 'student'])],
            'full_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20',
            'bio' => 'nullable|string',
        ]);

        $newPassword = $validated['password'] ?? null;

        // Hash password if provided
        if ($newPassword !== null) {
            $validated['password'] = Hash::make($newPassword);
        }

        $actor = $request->user();

        [$user, $issued] = AccountProtection::change($actor, function () use ($actor, $id, $validated, $newPassword) {
            $user = User::query()->lockForUpdate()->findOrFail($id);

            AccountProtection::assertUpdateAllowed($actor, $user, $validated);

            if (isset($validated['role']) && $validated['role'] !== $user->role) {
                RoleGrants::assertMayGrant($actor, $validated['role'], $user);
            }

            // Env-allowlisted admins must remain admins.
            if ($user->isProtectedAdmin() && isset($validated['role'])) {
                if ($validated['role'] !== 'admin') {
                    AccountProtection::recordRefusal($actor, $user, 'PROTECTED_ADMIN');
                }
                unset($validated['role']);
            }

            // The administrator role is never written here: it follows from an accepted invitation.
            $invite = ($validated['role'] ?? null) === 'admin' && ! $user->isAdmin();
            if ($invite) {
                AdminInvitations::assertDeliverable();
                unset($validated['role']);
            }

            $wasAdmin = $user->isAdmin();
            $previousRole = $user->role;
            $previousEmail = (string) $user->email;
            $recorded = ['name', 'email', 'role', 'full_name', 'phone'];
            $beforeChange = $user->only($recorded);

            if ($newPassword !== null && $wasAdmin && ($validated['role'] ?? 'admin') === 'admin') {
                $problem = AdminPassword::weakness($newPassword, $validated['email'] ?? $previousEmail);
                if ($problem !== null) {
                    throw ValidationException::withMessages(['password' => [$problem]]);
                }
            }

            // A reset link sent earlier must not undo a new password, or follow an old address.
            // Removed before the update, while the account still has the address it was sent to.
            if ($newPassword !== null || strcasecmp($validated['email'] ?? $previousEmail, $previousEmail) !== 0) {
                Password::broker()->deleteToken($user);
            }

            // A new address has not been proved to belong to anyone yet.
            if (strcasecmp($validated['email'] ?? $previousEmail, $previousEmail) !== 0) {
                EmailVerification::forget($user);
                $user->email_verified_at = null;
            }

            $user->update($validated);

            $emailChanged = strcasecmp($previousEmail, (string) $user->email) !== 0;

            // Values are recorded for the identifying fields only. A password is recorded as "changed",
            // never as a value, and a biography as a field name.
            $afterChange = $user->only($recorded);
            $changedFields = array_keys(array_filter($afterChange, fn ($value, $key) => (string) $value !== (string) $beforeChange[$key], ARRAY_FILTER_USE_BOTH));
            if ($user->wasChanged('bio')) {
                $changedFields[] = 'bio';
            }
            if ($changedFields !== [] || $newPassword !== null) {
                AuditTrail::log(
                    'user.updated',
                    $actor,
                    'user',
                    $user->id,
                    before: array_intersect_key($beforeChange, array_flip($changedFields)),
                    after: array_intersect_key($afterChange, array_flip($changedFields)),
                    context: ['fields' => $changedFields, 'sign_in_changed' => $newPassword !== null],
                    subject: $user,
                );
            }

            // Recorded under the same name as the role endpoints, so every role change is found together.
            if ($previousRole !== $user->role) {
                AuditTrail::log('user.role_changed', $actor, 'user', $user->id, before: ['role' => $previousRole], after: ['role' => $user->role], subject: $user);
            }

            if ($wasAdmin && ! $user->isAdmin()) {
                $user->tokens()->delete();
                AuditTrail::record('admin.demoted', $actor, $user, ['from' => 'admin', 'to' => $user->role]);
            } elseif ($newPassword !== null) {
                $this->endSessionsOnPasswordChange($actor, $user);
            }

            if ($wasAdmin && $newPassword !== null) {
                AuditTrail::record('admin.password_changed', $actor, $user);
            }

            if ($wasAdmin && $emailChanged) {
                AuditTrail::record('admin.email_changed', $actor, $user, ['from' => $previousEmail, 'to' => $user->email]);
            }

            // An invitation was made for a particular address and role.
            if ($emailChanged || $previousRole !== $user->role) {
                AdminInvitations::revoke($user, $actor);
            }

            return [$user, $invite ? AdminInvitations::issue($actor, $user) : null];
        });

        return $issued
            ? $this->invitationResponse($user->toArray(), [$issued], 202)
            : response()->json($user);
    }

    public function destroy(Request $request, string $id)
    {
        // Only admins can delete users
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $user = User::findOrFail($id);

        // Prevent deleting yourself
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Cannot delete your own account'], 400);
        }

        $actor = $request->user();

        return AccountProtection::change($actor, function () use ($actor, $user) {
            // Holds the row so no new record can be attached between the check and the delete.
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            AccountProtection::assertDeletable($locked);

            $records = $this->protectedRecords($locked);

            if ($records !== []) {
                $summary = collect($records)
                    ->map(fn (int $count, string $type) => str_replace('_', ' ', $type) . ': ' . $count)
                    ->implode(', ');

                return response()->json([
                    'message' => "This user cannot be deleted because academic or financial records are linked to the account ({$summary}). Deactivate the account instead to remove access and keep the history.",
                    'code' => 'USER_HAS_RECORDS',
                    'records' => $records,
                ], 409);
            }

            AdminInvitations::revoke($locked, $actor);

            if ($locked->isAdmin()) {
                AuditTrail::record('admin.deleted', $actor, $locked);
            }

            AuditTrail::log('user.deleted', $actor, 'user', $locked->id, before: $locked->only(['name', 'email', 'role', 'status']), subject: $locked);

            $locked->tokens()->delete();
            Password::broker()->deleteToken($locked);
            EmailVerification::forget($locked);
            // No foreign key reaches a polymorphic owner, so these are removed with the account.
            $locked->notifications()->delete();
            $locked->delete();

            return response()->json(['message' => 'User deleted successfully']);
        });
    }

    /**
     * Remove a user's access without touching any of their records.
     */
    public function deactivate(Request $request, string $id)
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $reason = $this->lifecycleReason($request);
        $user = User::findOrFail($id);
        $actor = $request->user();

        if ($user->id === $actor->id) {
            AccountProtection::recordRefusal($actor, $user, 'SELF_DEACTIVATION');

            return response()->json(['message' => 'Cannot deactivate your own account', 'code' => 'SELF_DEACTIVATION'], 400);
        }

        return AccountProtection::change($actor, function () use ($actor, $id, $reason) {
            $user = User::query()->lockForUpdate()->findOrFail($id);

            AccountProtection::assertDeactivatable($user);

            // A different restriction already on the account is kept, so that reactivating
            // cannot quietly lift it.
            $statusBefore = $user->status;
            if (! $user->isAccountRestricted()) {
                $user->status = 'suspended';
                $user->save();
            }
            AuditTrail::log('user.deactivated', $actor, 'user', $user->id, before: ['status' => $statusBefore], after: ['status' => $user->status], reason: $reason, context: ['sessions_ended' => true], subject: $user);
            $user->tokens()->delete();
            Password::broker()->deleteToken($user);
            EmailVerification::forget($user);
            AdminInvitations::revoke($user, $actor);

            if ($user->isAdmin()) {
                AuditTrail::record('admin.deactivated', $actor, $user, ['status' => $user->status]);
            }

            return response()->json(['message' => 'User deactivated successfully', 'user' => $user]);
        });
    }

    public function reactivate(Request $request, string $id)
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $reason = $this->lifecycleReason($request);
        $actor = $request->user();

        return AccountProtection::change($actor, function () use ($actor, $id, $reason) {
            $user = User::query()->lockForUpdate()->findOrFail($id);

            if ($user->isAccountRestricted()) {
                // Only deactivation is undone here. Other restrictions were applied deliberately.
                if ($user->status !== 'suspended') {
                    return response()->json([
                        'message' => "This account has the status \"{$user->status}\", which was not set by deactivation. It has been left unchanged.",
                        'code' => 'STATUS_NOT_REACTIVATABLE',
                    ], 409);
                }

                // A student who never completed a paid enrollment goes back to onboarding.
                $user->status = $user->isStudent() && ! $user->has_active_enrollment ? 'pending' : 'active';
                $user->save();
                $this->releaseRestrictions($user, $actor, $reason);

                AuditTrail::log('user.reactivated', $actor, 'user', $user->id, before: ['status' => 'suspended'], after: ['status' => $user->status], reason: $reason, subject: $user);

                if ($user->isAdmin()) {
                    // Nothing opened before the restriction comes back to life.
                    $user->tokens()->delete();
                    AuditTrail::record('admin.reactivated', $actor, $user);
                }
            }

            return response()->json(['message' => 'User reactivated successfully', 'user' => $user]);
        });
    }

    /** Both lifecycle actions are recorded with the administrator's reason. */
    private function lifecycleReason(Request $request): string
    {
        return $request->validate(['reason' => 'required|string|min:3|max:500'])['reason'];
    }

    /**
     * An account restriction already on record (#18, for example one backfilled from an older
     * status) is not left open on an account that has been reopened. Writing new restriction
     * records belongs to #33.
     */
    private function releaseRestrictions(User $user, User $actor, string $reason): void
    {
        if (! Schema::hasTable('restrictions')) {
            return;
        }

        $user->activeRestrictions()
            ->where('scope', Restriction::SCOPE_ACCOUNT)
            ->get()
            ->each(fn (Restriction $restriction) => $restriction->release($actor, Redactor::text($reason)));
    }

    /** Withdraw an activation link that has not been used. */
    public function cancelInvitation(Request $request, string $id)
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $actor = $request->user();

        $revoked = AccountProtection::change($actor, fn () => AdminInvitations::revoke(
            User::query()->lockForUpdate()->findOrFail($id),
            $actor,
        ));

        return response()->json(['revoked' => $revoked]);
    }

    /**
     * Counts of the records that deleting this user would destroy (the foreign keys cascade)
     * or that the database would refuse to orphan (course ownership). Empty means safe to delete.
     * An unfinished registration (enrollment_intents) is not a protected record.
     *
     * @return array<string, int>
     */
    private function protectedRecords(User $user): array
    {
        $references = [
            'enrollments' => ['enrollments', ['student_id']],
            'payments' => ['payments', ['student_id']],
            'certificates' => ['certificates', ['student_id']],
            'submissions' => ['submissions', ['user_id']],
            'grades_given' => ['grades', ['graded_by']],
            'assignments' => ['assignments', ['created_by']],
            'courses' => ['courses', ['instructor_id']],
            'announcements' => ['announcements', ['author_id']],
            'messages' => ['messages', ['sender_id', 'recipient_id']],
            // Added by a Phase 3 migration; its foreign key refuses the delete.
            'notices' => ['notices', ['user_id']],
            // Restriction history (#18); its foreign key refuses the delete too.
            'restrictions' => ['restrictions', ['user_id']],
        ];

        $counts = [];

        foreach ($references as $type => [$table, $columns]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $counts[$type] = DB::table($table)
                ->where(function ($query) use ($columns, $user) {
                    foreach ($columns as $column) {
                        $query->orWhere($column, $user->id);
                    }
                })
                ->count();
        }

        return array_filter($counts);
    }

    public function updateRole(Request $request, string $id)
    {
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $validated = $request->validate([
            'role' => ['required', Rule::in(['admin', 'instructor', 'student'])],
        ]);

        $actor = $request->user();

        [$user, $issued] = AccountProtection::change($actor, function () use ($actor, $id, $validated) {
            $user = User::query()->lockForUpdate()->findOrFail($id);

            return [$user, $this->applyRole($actor, $user, $validated['role'])];
        });

        return $issued
            ? $this->invitationResponse($user->toArray(), [$issued], 202)
            : response()->json($user);
    }

    public function bulkRole(Request $request)
    {
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $validated = $request->validate([
            'role' => ['required', Rule::in(['admin', 'instructor', 'student'])],
            'ids' => ['required', 'array'],
            'ids.*' => ['required'],
        ]);

        $role = $validated['role'];
        $ids = $validated['ids'];
        $actor = $request->user();

        // All or nothing: a refusal for any one account leaves every account unchanged.
        [$found, $issued] = AccountProtection::change($actor, function () use ($actor, $ids, $role) {
            $users = User::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            $issued = $users
                ->map(fn (User $user) => $this->applyRole($actor, $user, $role))
                ->filter()
                ->values()
                ->all();

            return [$users->count(), $issued];
        });

        $payload = ['updated' => $found - count($issued), 'invited' => count($issued)];

        return $issued
            ? $this->invitationResponse($payload, $issued, 202)
            : response()->json($payload);
    }

    /**
     * @return array{invitation: AdminInvitation, token: string}|null the invitation to send,
     *                                                                when the account has been invited instead of changed
     */
    private function applyRole(User $actor, User $user, string $role): ?array
    {
        // Env-allowlisted admins must remain admins.
        if ($user->isProtectedAdmin()) {
            if ($role !== 'admin') {
                AccountProtection::recordRefusal($actor, $user, 'PROTECTED_ADMIN');
            }

            return null;
        }

        // Giving the role the account already has changes nothing, so nothing is checked or recorded.
        if ($user->role !== $role) {
            RoleGrants::assertMayGrant($actor, $role, $user);
        }

        if ($role === 'admin') {
            if ($user->isAdmin()) {
                return null;
            }

            AccountProtection::assertRoleAssignable($user, $role);
            AdminInvitations::assertDeliverable();

            return AdminInvitations::issue($actor, $user);
        }

        // Giving another role withdraws any invitation still open.
        AdminInvitations::revoke($user, $actor);

        $wasAdmin = $user->isAdmin();
        $roleBefore = $user->role;
        $user->role = $role;
        $user->save();

        if ($roleBefore !== $role) {
            AuditTrail::log('user.role_changed', $actor, 'user', $user->id, before: ['role' => $roleBefore], after: ['role' => $role], subject: $user);
        }

        if ($wasAdmin) {
            $user->tokens()->delete();
            AuditTrail::record('admin.demoted', $actor, $user, ['from' => 'admin', 'to' => $role]);
        }

        return null;
    }

    /**
     * Send the invitations of a committed change and describe the result.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array{invitation: AdminInvitation, token: string}>  $issued
     */
    private function invitationResponse(array $payload, array $issued, int $status)
    {
        $unsent = count(array_filter($issued, fn (array $one) => ! AdminInvitations::deliver($one)));

        if ($unsent > 0) {
            return response()->json([
                'message' => "The request was saved, but {$unsent} activation email(s) could not be sent. No role was granted to those accounts. Check email delivery and try again.",
                'code' => 'INVITATION_NOT_SENT',
            ] + $payload, 502);
        }

        return response()->json([
            'message' => 'An activation link was sent by email. The administrator role is granted only after the account owner uses it to set a new password.',
            'code' => 'ADMIN_ACTIVATION_REQUIRED',
            'admin_invitation' => [
                'status' => 'sent',
                'expires_at' => $issued[0]['invitation']->expires_at->toIso8601String(),
            ],
        ] + $payload, $status);
    }

    /**
     * A new password ends the account's sessions. When administrators change their own
     * password, the session making the request is kept.
     */
    private function endSessionsOnPasswordChange(User $actor, User $user): void
    {
        $current = $user->is($actor) ? $actor->currentAccessToken() : null;

        $user->tokens()
            ->when($current instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($current->getKey()))
            ->delete();
    }

    public function enrollments(Request $request, string $id)
    {
        if (! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $student = User::find($id);
        if (! $student) {
            return response()->json([]);
        }

        $enrollments = Enrollment::query()
            ->where('student_id', $student->id)
            ->orderByDesc('enrolled_at')
            ->get(['id', 'course_id', 'payment_status', 'enrolled_at']);

        return response()->json($enrollments);
    }
}
