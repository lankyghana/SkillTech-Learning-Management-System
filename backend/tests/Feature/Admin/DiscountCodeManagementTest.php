<?php

namespace Tests\Feature\Admin;

use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\SecurityAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class DiscountCodeManagementTest extends AdminTestCase
{
    private function body(array $overrides = []): array
    {
        return array_merge(['code' => 'WELCOME10', 'type' => 'percent', 'percent' => 10], $overrides);
    }

    private function create(array $overrides = []): string
    {
        return $this->asAdmin()->postJson('/api/admin/discount-codes', $this->body($overrides))->assertCreated()->json('id');
    }

    public function test_only_administrators_can_manage_codes(): void
    {
        $id = $this->create();

        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/discount-codes')->assertStatus($expected);
            $client->postJson('/api/admin/discount-codes', $this->body(['code' => 'OTHER10']))->assertStatus($expected);
            $client->putJson("/api/admin/discount-codes/{$id}", ['description' => 'x'])->assertStatus($expected);
            $client->postJson("/api/admin/discount-codes/{$id}/deactivate")->assertStatus($expected);
        }

        $this->assertTrue((bool) DB::table('discount_codes')->where('id', $id)->value('active'));
    }

    public function test_a_percentage_code_is_created_uppercase_with_basis_points(): void
    {
        $this->asAdmin()->postJson('/api/admin/discount-codes', $this->body(['code' => 'spring-12', 'percent' => 12.5]))
            ->assertCreated()
            ->assertJsonPath('code', 'SPRING-12')
            ->assertJsonPath('percent', 12.5)
            ->assertJsonPath('all_courses', true)
            ->assertJsonPath('active', true);

        $this->assertSame(1250, (int) DB::table('discount_codes')->value('percent_bp'));
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'discount_code.created')->count());
    }

    public function test_a_fixed_code_needs_an_amount_and_a_currency(): void
    {
        $this->asAdmin()->postJson('/api/admin/discount-codes', ['code' => 'FIXED50', 'type' => 'fixed', 'amount_minor' => 5000])
            ->assertStatus(422)->assertJsonValidationErrors('amount_minor');

        $this->asAdmin()->postJson('/api/admin/discount-codes', ['code' => 'FIXED50', 'type' => 'fixed', 'amount_minor' => 5000, 'currency' => 'ghs'])
            ->assertCreated()->assertJsonPath('currency', 'GHS')->assertJsonPath('amount_minor', 5000);
    }

    public function test_a_code_is_generated_when_none_is_given_and_never_repeats_one(): void
    {
        $first = $this->asAdmin()->postJson('/api/admin/discount-codes', ['type' => 'percent', 'percent' => 5, 'prefix' => 'jan'])
            ->assertCreated()->json('code');
        $this->assertMatchesRegularExpression('/^JAN-[A-HJ-NP-Z2-9]{8}$/', $first);

        $suggested = $this->asAdmin()->getJson('/api/admin/discount-codes/suggest')->assertOk()->json('code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{10}$/', $suggested);
        $this->assertSame(1, DiscountCode::query()->count(), 'suggesting stores nothing');
    }

    public function test_a_code_text_must_be_unique_in_any_case(): void
    {
        $this->create();

        $this->asAdmin()->postJson('/api/admin/discount-codes', $this->body(['code' => 'welcome10']))
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_percentage_over_100_or_a_past_expiry_is_refused(): void
    {
        $this->asAdmin()->postJson('/api/admin/discount-codes', $this->body(['percent' => 101]))->assertStatus(422)->assertJsonValidationErrors('percent');
        $this->asAdmin()->postJson('/api/admin/discount-codes', $this->body(['expires_at' => now()->subDay()->toDateTimeString()]))->assertStatus(422)->assertJsonValidationErrors('expires_at');
    }

    public function test_a_code_can_be_limited_to_courses(): void
    {
        $course = $this->priced();

        $this->asAdmin()->postJson('/api/admin/discount-codes', $this->body(['all_courses' => false]))
            ->assertStatus(422)->assertJsonValidationErrors('course_ids');

        $this->asAdmin()->postJson('/api/admin/discount-codes', $this->body(['all_courses' => false, 'course_ids' => [(string) $course->id]]))
            ->assertCreated()->assertJsonPath('courses.0.id', (string) $course->id);
    }

    public function test_a_code_is_switched_off_and_on_and_each_change_is_audited(): void
    {
        $id = $this->create();

        $this->asAdmin()->postJson("/api/admin/discount-codes/{$id}/deactivate")->assertOk()->assertJsonPath('active', false);
        $this->asAdmin()->postJson("/api/admin/discount-codes/{$id}/deactivate")->assertOk();
        $this->asAdmin()->postJson("/api/admin/discount-codes/{$id}/activate")->assertOk()->assertJsonPath('active', true);

        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'discount_code.deactivated')->count());
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'discount_code.activated')->count());
    }

    public function test_the_text_of_a_code_cannot_be_changed(): void
    {
        $id = $this->create();

        $this->asAdmin()->putJson("/api/admin/discount-codes/{$id}", ['code' => 'NEWTEXT1'])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_what_a_used_code_takes_off_cannot_change_but_its_limits_can(): void
    {
        $id = $this->create();
        $student = $this->makeUser();
        DiscountRedemption::query()->create([
            'discount_code_id' => $id, 'code' => 'WELCOME10', 'student_id' => $student->id, 'course_id' => (string) $this->priced()->id,
            'status' => 'redeemed', 'original_total_minor' => 100000, 'discount_minor' => 10000, 'final_total_minor' => 90000, 'currency' => 'GHS', 'redeemed_at' => now(),
        ]);

        $this->asAdmin()->putJson("/api/admin/discount-codes/{$id}", ['type' => 'percent', 'percent' => 50])->assertStatus(422);
        $this->asAdmin()->putJson("/api/admin/discount-codes/{$id}", ['percent' => 10, 'max_uses' => 5, 'description' => 'Spring'])
            ->assertOk()->assertJsonPath('max_uses', 5)->assertJsonPath('redeemed_count', 1);
        $this->asAdmin()->putJson("/api/admin/discount-codes/{$id}", ['max_uses' => 0])->assertStatus(422);

        $this->assertSame(1000, (int) DB::table('discount_codes')->where('id', $id)->value('percent_bp'));
    }

    public function test_usage_statistics_are_grouped_by_currency(): void
    {
        $id = $this->create();
        $course = $this->priced();
        foreach ([['GHS', 100000, 10000], ['USD', 5000, 500]] as $n => [$currency, $original, $discount]) {
            DiscountRedemption::query()->create([
                'discount_code_id' => $id, 'code' => 'WELCOME10', 'student_id' => $this->makeUser()->id, 'course_id' => (string) $course->id,
                'status' => 'redeemed', 'original_total_minor' => $original, 'discount_minor' => $discount, 'final_total_minor' => $original - $discount,
                'currency' => $currency, 'redeemed_at' => now(),
            ]);
        }

        $totals = $this->asAdmin()->getJson("/api/admin/discount-codes/{$id}")->assertOk()->json('totals');
        $this->assertSame([['currency' => 'GHS', 'uses' => 1, 'original_minor' => 100000, 'discount_minor' => 10000, 'final_minor' => 90000],
            ['currency' => 'USD', 'uses' => 1, 'original_minor' => 5000, 'discount_minor' => 500, 'final_minor' => 4500]], $totals);

        $this->asAdmin()->getJson("/api/admin/discount-codes/{$id}/redemptions")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_the_list_filters_by_status_and_searches(): void
    {
        $this->create(['code' => 'ACTIVE10']);
        $off = $this->create(['code' => 'OFF10']);
        $this->asAdmin()->postJson("/api/admin/discount-codes/{$off}/deactivate");

        $this->asAdmin()->getJson('/api/admin/discount-codes?status=inactive')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'OFF10');
        $this->asAdmin()->getJson('/api/admin/discount-codes?search=active')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_there_is_no_way_to_delete_a_code(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'discount-codes')) {
                $this->assertNotContains('DELETE', $route->methods());
            }
        }
    }

    public function test_the_database_refuses_to_delete_a_code_that_was_used(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite does not enforce foreign keys here; MySQL does.');
        }

        $id = $this->create();
        DiscountRedemption::query()->create([
            'discount_code_id' => $id, 'code' => 'WELCOME10', 'student_id' => $this->makeUser()->id, 'course_id' => (string) $this->priced()->id,
            'status' => 'redeemed', 'original_total_minor' => 1, 'discount_minor' => 0, 'final_total_minor' => 1, 'currency' => 'GHS',
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('discount_codes')->where('id', $id)->delete();
    }
}
