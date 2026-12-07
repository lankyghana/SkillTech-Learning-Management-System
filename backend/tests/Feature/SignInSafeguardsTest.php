<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SignInSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/** The overlapping cases themselves need MySQL: tests/Concurrency/SignInConcurrencyTest.php. */
class SignInSafeguardsTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    public function test_a_session_is_issued_for_an_unchanged_account(): void
    {
        $user = $this->makeUser();

        $this->assertNotNull(SignInSession::issue($user));
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_no_session_is_issued_once_the_account_differs_from_what_was_checked(): void
    {
        $changes = [
            'deactivated' => fn (User $user) => $user->forceFill(['status' => 'suspended'])->save(),
            'password changed' => fn (User $user) => $user->forceFill(['password' => 'another-Pass-1'])->save(),
            'role changed' => fn (User $user) => $user->forceFill(['role' => 'instructor'])->save(),
            'deleted' => fn (User $user) => $user->delete(),
        ];

        foreach ($changes as $name => $change) {
            $checked = $this->makeUser();
            $change(User::findOrFail($checked->id));

            $this->assertNull(SignInSession::issue($checked), $name);
            $this->assertSame(0, $checked->tokens()->count(), $name);
        }
    }
}
