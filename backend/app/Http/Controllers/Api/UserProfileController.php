<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\UploadRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class UserProfileController extends Controller
{
    public function update(Request $request)
    {
        $user = $request->user();

        // What anyone may change about themselves here is exactly the fields below (full name,
        // phone, biography, photo). Everything that decides what an account can do is refused, not
        // quietly dropped, so a client that tries it learns that it did not work (#77). Password
        // has its own endpoint, and an email address its own verification.
        $validated = $request->validate([
            'role' => 'prohibited',
            'status' => 'prohibited',
            'email' => 'prohibited',
            'password' => 'prohibited',
            'has_active_enrollment' => 'prohibited',
            'instructor_id' => 'prohibited',
            'course_id' => 'prohibited',
            'course_ids' => 'prohibited',
            'courses' => 'prohibited',
            'cohort_id' => 'prohibited',
            'full_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
            'bio' => 'nullable|string|max:2000',
            'remove_avatar' => 'nullable|in:true,false,1,0',
            'avatar' => ['nullable', ...UploadRules::for(UploadRules::AVATAR)],
        ], UploadRules::messages(UploadRules::AVATAR, 'avatar'));

        if (array_key_exists('full_name', $validated)) {
            $fullName = trim((string) ($validated['full_name'] ?? ''));
            $user->full_name = $fullName;
            // Keep legacy `name` in sync for places that still use it.
            $user->name = $fullName;
        }

        if (array_key_exists('phone', $validated)) {
            $user->phone = (string) ($validated['phone'] ?? '');
        }

        if (array_key_exists('bio', $validated)) {
            $user->bio = (string) ($validated['bio'] ?? '');
        }

        $removeAvatar = false;
        if (array_key_exists('remove_avatar', $validated)) {
            $raw = (string) ($validated['remove_avatar'] ?? '');
            $removeAvatar = in_array(strtolower($raw), ['true', '1'], true);
        }

        if ($removeAvatar) {
            $this->deleteAvatarIfStoredLocally($user->avatar_url);
            $user->avatar_url = null;
        }

        if ($request->hasFile('avatar')) {
            $file = $request->file('avatar');
            $path = $file->store('avatars', 'public');
            $user->avatar_url = asset('storage/' . $path);
        }

        $user->save();

        return response()->json($user->fresh());
    }

    private function deleteAvatarIfStoredLocally(?string $avatarUrl): void
    {
        if (! $avatarUrl) {
            return;
        }

        // Expected format: https://host/storage/<path>
        $pos = strpos($avatarUrl, '/storage/');
        if ($pos === false) {
            return;
        }

        $relative = substr($avatarUrl, $pos + strlen('/storage/'));
        if (! $relative) {
            return;
        }

        // Only delete files in our avatars folder.
        if (! str_starts_with($relative, 'avatars/')) {
            return;
        }

        try {
            Storage::disk('public')->delete($relative);
        } catch (\Throwable $e) {
            // best-effort cleanup
        }
    }
}
