<?php

namespace App\Services\Admin;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\InstallmentPlan;
use App\Models\InstallmentPlanItem;
use App\Models\StudentInstallment;
use App\Models\User;
use App\Services\Payments\PaymentAllocator;
use App\Support\Admin\Refused;
use App\Support\Admin\SettingsRegistry;
use App\Support\AuditTrail;
use App\Support\Currency;
use App\Support\Payments\CourseLock;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Administrator-managed installment plans, and issuing a plan's schedule to an enrolment.
 *
 * A course has at most one active plan. A new enrolment gets its schedule from that plan, in the
 * transaction that creates it (generateForNewEnrollment); an administrator can also issue one.
 *
 * How plan changes reach existing enrolments: they do not. A schedule issued to an enrolment is a
 * copy of the plan's items taken at that moment (see StudentInstallment). Editing, retiring or
 * re-pricing a plan afterwards leaves every issued schedule as it was; issuing again replaces an
 * enrolment's schedule, keeps the old rows as history and needs a reason.
 *
 * Nothing here writes an enrolment balance or a payment. What a student owes stays what payment
 * fulfilment calculates: the enrolment's agreed total less successful payments.
 */
final class InstallmentPlans
{
    public const MIN_ITEMS = 2;

    public const MAX_ITEMS = 24;

    public const MAX_GRACE_DAYS = 90;

    /** The reason recorded for a schedule made by enrolling, not by an administrator's request. */
    public const GENERATED = 'Generated when the enrolment was created.';

    /** The fee a plan must add up to: the course price in minor units. */
    public static function feeMinor(Course $course): int
    {
        return (int) round(((float) $course->price) * 100);
    }

    /** Whether the plan still adds up to its course's price, in the course's currency. */
    public static function reconciles(InstallmentPlan $plan, Course $course): bool
    {
        return (int) $plan->total_minor === self::feeMinor($course)
            && strtoupper((string) $plan->currency) === Currency::forCourse($course->currency);
    }

    /**
     * @param  array{course_id: string, name: string, grace_days?: int, items: list<array<string, mixed>>}  $data
     */
    public function create(User $actor, array $data): InstallmentPlan
    {
        return DB::transaction(function () use ($actor, $data) {
            /** @var Course $course */
            $course = Course::query()->findOrFail($data['course_id']);
            $currency = $this->courseCurrency($course);
            $items = $this->checkedItems($data['items'], $course, $currency);
            $grace = (int) ($data['grace_days'] ?? SettingsRegistry::defaultGraceDays());

            $plan = InstallmentPlan::query()->create([
                'course_id' => (string) $course->id,
                'name' => $data['name'],
                'currency' => $currency,
                'total_minor' => array_sum(array_column($items, 'amount_minor')),
                'installment_count' => count($items),
                'grace_days' => $grace,
                'status' => InstallmentPlan::DRAFT,
                'version' => 1,
                'created_by' => $actor->id,
            ]);
            $this->writeItems($plan, $items);

            AuditTrail::log('installment_plan.created', $actor, 'installment_plan', $plan->id, after: [
                'course_id' => (string) $course->id,
                'name' => $plan->name,
                'currency' => $currency,
                'total_minor' => $plan->total_minor,
                'installment_count' => $plan->installment_count,
                'grace_days' => $grace,
            ]);

            return $plan->load(['course', 'items']);
        });
    }

    /**
     * @param  array{name?: string, grace_days?: int, items?: list<array<string, mixed>>}  $data
     */
    public function update(User $actor, string $planId, array $data): InstallmentPlan
    {
        return DB::transaction(function () use ($actor, $planId, $data) {
            /** @var InstallmentPlan $plan */
            $plan = InstallmentPlan::query()->lockForUpdate()->findOrFail($planId);
            $before = ['name' => $plan->name, 'grace_days' => $plan->grace_days, 'total_minor' => $plan->total_minor, 'installment_count' => $plan->installment_count, 'version' => $plan->version];
            $scheduleChanged = false;

            if (array_key_exists('name', $data)) {
                $plan->name = $data['name'];
            }

            if (array_key_exists('grace_days', $data) && (int) $data['grace_days'] !== (int) $plan->grace_days) {
                $plan->grace_days = (int) $data['grace_days'];
                $scheduleChanged = true;
            }

            if (array_key_exists('items', $data)) {
                $course = Course::query()->findOrFail($plan->course_id);
                $currency = $this->courseCurrency($course);
                $items = $this->checkedItems($data['items'], $course, $currency);

                $plan->items()->delete();
                $this->writeItems($plan, $items);
                $plan->currency = $currency;
                $plan->total_minor = array_sum(array_column($items, 'amount_minor'));
                $plan->installment_count = count($items);
                $scheduleChanged = true;
            }

            // A plan in use gets a new version when its terms change; schedules already issued keep
            // the version they were issued from.
            if ($scheduleChanged && $plan->status !== InstallmentPlan::DRAFT) {
                $plan->version++;
            }
            $plan->save();

            AuditTrail::log('installment_plan.updated', $actor, 'installment_plan', $plan->id, $before, [
                'name' => $plan->name, 'grace_days' => $plan->grace_days, 'total_minor' => $plan->total_minor,
                'installment_count' => $plan->installment_count, 'version' => $plan->version,
            ], context: ['issued_schedules_unchanged' => true]);

            return $plan->load(['course', 'items']);
        });
    }

    public function activate(User $actor, string $planId): InstallmentPlan
    {
        // A plan's course never changes, so it can be read before locking: the course has to be
        // locked first, in the order everything else uses (course, then plan).
        $courseId = InstallmentPlan::query()->findOrFail($planId)->course_id;

        return DB::transaction(function () use ($actor, $planId, $courseId) {
            // Exclusive: two activations for one course run one after the other, so the check
            // below cannot pass for both.
            $course = CourseLock::exclusive($courseId);

            /** @var InstallmentPlan $plan */
            $plan = InstallmentPlan::query()->lockForUpdate()->findOrFail($planId);

            if ($plan->status === InstallmentPlan::ACTIVE) {
                throw new Refused(409, 'INVALID_STATE', 'The plan is already active.', ['status' => $plan->status]);
            }

            $other = InstallmentPlan::query()
                ->where('course_id', $plan->course_id)
                ->where('status', InstallmentPlan::ACTIVE)
                ->value('id');
            if ($other !== null) {
                throw new Refused(409, 'COURSE_HAS_ACTIVE_PLAN', 'This course already has an active plan. Deactivate it before activating another.', [
                    'active_plan_id' => (string) $other,
                ]);
            }

            if (! self::reconciles($plan, $course)) {
                throw new Refused(409, 'PLAN_OUT_OF_SYNC', 'The plan no longer adds up to the course fee. Edit its installments before activating it.', [
                    'fee_minor' => self::feeMinor($course),
                    'plan_total_minor' => (int) $plan->total_minor,
                    'course_currency' => Currency::forCourse($course->currency),
                    'plan_currency' => $plan->currency,
                ]);
            }

            $from = $plan->status;
            $plan->status = InstallmentPlan::ACTIVE;
            $plan->save();

            AuditTrail::log('installment_plan.activated', $actor, 'installment_plan', $plan->id, ['status' => $from], ['status' => $plan->status]);

            return $plan->load(['course', 'items']);
        });
    }

    public function deactivate(User $actor, string $planId): InstallmentPlan
    {
        return DB::transaction(function () use ($actor, $planId) {
            /** @var InstallmentPlan $plan */
            $plan = InstallmentPlan::query()->lockForUpdate()->findOrFail($planId);

            if ($plan->status !== InstallmentPlan::ACTIVE) {
                throw new Refused(409, 'INVALID_STATE', 'Only an active plan can be deactivated.', ['status' => $plan->status]);
            }

            $plan->status = InstallmentPlan::RETIRED;
            $plan->save();

            // Schedules already issued are untouched: they were copied from the plan.
            AuditTrail::log('installment_plan.deactivated', $actor, 'installment_plan', $plan->id, ['status' => InstallmentPlan::ACTIVE], ['status' => $plan->status], context: ['issued_schedules_unchanged' => true]);

            return $plan->load(['course', 'items']);
        });
    }

    /**
     * Issue a plan's schedule to an enrolment. Replaces the enrolment's current schedule, if any;
     * issuing the version it already has changes nothing. The enrolment's amounts, deadline and
     * payments are not changed.
     *
     * @return array{created: bool, schedule: list<array<string, mixed>>}
     */
    public function issue(User $actor, string $enrollmentId, string $planId, string $reason): array
    {
        // Whose enrolment, and for which course: neither ever changes, and both are needed to lock
        // in the order student, course, enrolment before reading anything else.
        $owner = DB::table('enrollments')->where('id', $enrollmentId)->first(['student_id', 'course_id']);
        if ($owner === null) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }
        $studentId = $owner->student_id;

        $created = DB::transaction(function () use ($actor, $studentId, $owner, $enrollmentId, $planId, $reason) {
            $student = StudentPaymentLock::acquire($studentId)
                ?? throw (new ModelNotFoundException)->setModel(User::class, [$studentId]);

            // Shared, after the student's lock and before the enrolment's row: the fee compared
            // below cannot change before this transaction ends. See CourseLock.
            $course = CourseLock::shared($owner->course_id);

            $row = DB::table('enrollments')->where('id', $enrollmentId)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);

            if (in_array($row->status ?? null, [Enrollment::STATUS_WITHDRAWN, Enrollment::STATUS_COMPLETED], true)) {
                throw new Refused(409, 'ENROLLMENT_NOT_OPEN', 'A schedule cannot be issued to a withdrawn or completed enrolment.', ['status' => $row->status]);
            }

            // Shared, last: a plan edit or retirement waits for this issue, and this issue waits for one
            // in progress and copies what it wrote, not the version it replaced. Plan edits lock only
            // the plan row, so this cannot be one end of a cycle. The items are read after the lock.
            /** @var InstallmentPlan $plan */
            $plan = InstallmentPlan::query()->sharedLock()->findOrFail($planId);
            if ($plan->status !== InstallmentPlan::ACTIVE) {
                throw new Refused(409, 'PLAN_NOT_ACTIVE', 'Only an active plan can be issued.', ['status' => $plan->status]);
            }
            if ((string) $plan->course_id !== (string) $row->course_id) {
                throw new Refused(422, 'PLAN_COURSE_MISMATCH', 'The plan belongs to a different course.');
            }

            if (! self::reconciles($plan, $course)) {
                throw new Refused(409, 'PLAN_OUT_OF_SYNC', 'The plan no longer adds up to the course fee.', [
                    'fee_minor' => self::feeMinor($course),
                    'plan_total_minor' => (int) $plan->total_minor,
                ]);
            }

            // The enrolment was priced when it was created. A plan for a different amount would
            // describe a debt the enrolment does not have.
            $enrolmentTotalMinor = (int) round(((float) $row->total_price) * 100);
            if ($enrolmentTotalMinor !== (int) $plan->total_minor) {
                throw new Refused(409, 'PLAN_FEE_MISMATCH', 'The plan does not add up to the amount this enrolment was priced at.', [
                    'enrollment_total_minor' => $enrolmentTotalMinor,
                    'plan_total_minor' => (int) $plan->total_minor,
                ]);
            }

            // Every writer of this enrolment's schedule holds the student's lock, so this read is
            // still true when the rows are written.
            $previous = StudentInstallment::query()->where('enrollment_id', $enrollmentId)->whereNull('superseded_at');
            $current = (clone $previous)->first(['plan_id', 'plan_version']);
            if ($current && (string) $current->plan_id === (string) $plan->id && (int) $current->plan_version === (int) $plan->version) {
                return false;
            }
            $previousPlanId = $current?->plan_id;
            $previous->update(['superseded_at' => now()]
                + (Schema::hasColumn('student_installments', 'status') ? ['status' => StudentInstallment::STATUS_SUPERSEDED] : []));

            $this->copy($plan, $enrollmentId, $actor->id);

            AuditTrail::log(
                'enrollment.installments_issued',
                $actor,
                'enrollment',
                $enrollmentId,
                before: $previousPlanId ? ['plan_id' => $previousPlanId] : [],
                after: ['plan_id' => $plan->id, 'plan_version' => $plan->version, 'installment_count' => $plan->installment_count, 'total_minor' => (int) $plan->total_minor],
                reason: $reason,
                context: ['balance_unchanged' => true],
                subject: $student,
            );

            return true;
        }, 3);

        // Payments already made move onto the new schedule: the old rows' allocations are reversed
        // and the new ones filled by the same rule (#44). A failure is reported, never undoes the issue.
        if ($created) {
            rescue(fn () => app(PaymentAllocator::class)->sync($enrollmentId, $actor));
        }

        return ['created' => $created, 'schedule' => InstallmentSchedule::forEnrollment($enrollmentId, $studentId, (string) $owner->course_id)];
    }

    /**
     * Gives an enrolment that is being created its schedule from the course's active plan. Call
     * inside the transaction that inserts the enrolment, which must already hold the student's lock
     * and the course lock: enrolment and schedule then appear together or not at all, and since an
     * enrolment is created once, so is its schedule.
     *
     * A course without an active plan needs nothing. Where there is a plan but it cannot describe
     * this enrolment's debt, no schedule is made and the audit log says why; the enrolment is never
     * repriced and never refused for it.
     */
    public function generateForNewEnrollment(string $enrollmentId, Course $course, int $agreedTotalMinor, User $student, ?User $actor = null, bool $scaleToTotal = false): void
    {
        // False until the installment migration has run, so enrolling works on either side of it.
        if (! Schema::hasTable('student_installments') || $agreedTotalMinor <= 0) {
            return;
        }

        // This transaction has already read other rows, so a plain read can be older than a plan
        // edit that has since committed. Candidates are therefore locked one by one, by key, and
        // judged by what the locking read returns.
        $plans = InstallmentPlan::query()
            ->where('course_id', (string) $course->id)
            ->where('status', InstallmentPlan::ACTIVE)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => InstallmentPlan::query()->whereKey($id)->sharedLock()->first())
            ->filter(fn (?InstallmentPlan $plan) => $plan?->status === InstallmentPlan::ACTIVE)
            ->values();

        if ($plans->isEmpty()) {
            return;
        }

        $plan = $plans->first();
        $why = match (true) {
            // Only from data older than the one-active-plan rule: which one was meant is not known.
            $plans->count() > 1 => 'SEVERAL_ACTIVE_PLANS',
            ! self::reconciles($plan, $course) => 'PLAN_OUT_OF_SYNC',
            // A discounted enrolment is below the plan's total on purpose: its installments are scaled to it.
            ! $scaleToTotal && (int) $plan->total_minor !== $agreedTotalMinor => 'PLAN_FEE_MISMATCH',
            $scaleToTotal && $agreedTotalMinor > (int) $plan->total_minor => 'PLAN_FEE_MISMATCH',
            default => null,
        };

        if ($why !== null) {
            AuditTrail::log('enrollment.installments_not_generated', $actor, 'enrollment', $enrollmentId,
                after: ['course_id' => (string) $course->id, 'enrollment_total_minor' => $agreedTotalMinor],
                context: ['why' => $why],
                subject: $student,
            );

            return;
        }

        $this->copy($plan, $enrollmentId, $actor?->id, $scaleToTotal ? $agreedTotalMinor : null);

        AuditTrail::log('enrollment.installments_issued', $actor, 'enrollment', $enrollmentId,
            after: ['plan_id' => $plan->id, 'plan_version' => $plan->version, 'installment_count' => $plan->installment_count, 'total_minor' => (int) $plan->total_minor]
                + ($scaleToTotal ? ['scaled_to_minor' => $agreedTotalMinor] : []),
            reason: self::GENERATED,
            context: ['automatic' => true, 'balance_unchanged' => true],
            subject: $student,
        );
    }

    /** Writes an enrolment's own rows from a plan the caller has locked. */
    private function copy(InstallmentPlan $plan, string $enrollmentId, ?int $issuedBy, ?int $scaledToMinor = null): void
    {
        // A locking read, like the plan's own: the items of the version just read, never a snapshot
        // taken before an edit.
        $items = $plan->items()->sharedLock()->orderBy('sequence')->get();
        $amounts = $this->scaledAmounts($items->pluck('amount_minor')->map(fn ($a) => (int) $a)->all(), (int) $plan->total_minor, $scaledToMinor);

        foreach ($items as $index => $item) {
            // An installment scaled down to nothing is left out; the others keep their sequence numbers.
            if ($amounts[$index] <= 0) {
                continue;
            }

            StudentInstallment::query()->create([
                'enrollment_id' => $enrollmentId,
                'plan_id' => $plan->id,
                'plan_version' => $plan->version,
                'sequence' => $item->sequence,
                'amount_minor' => $amounts[$index],
                'currency' => $plan->currency,
                'due_on' => $item->due_on,
                'grace_ends_on' => Carbon::parse($item->due_on)->addDays((int) $plan->grace_days),
                'issued_by' => $issuedBy,
            ]);
        }
    }

    /**
     * The plan's amounts scaled so they add up to $targetMinor: each is shrunk in proportion, rounded
     * down, and the last takes the remainder. With no target the amounts are returned as they are.
     *
     * @param  list<int>  $amounts
     * @return list<int>
     */
    private function scaledAmounts(array $amounts, int $planTotal, ?int $targetMinor): array
    {
        if ($targetMinor === null || $targetMinor === $planTotal || $planTotal <= 0) {
            return $amounts;
        }

        $scaled = array_map(fn (int $amount) => intdiv($amount * $targetMinor, $planTotal), $amounts);
        $scaled[array_key_last($scaled)] += $targetMinor - array_sum($scaled);

        return $scaled;
    }

    private function courseCurrency(Course $course): string
    {
        $currency = Currency::forCourse($course->currency);
        if ($currency === '') {
            throw ValidationException::withMessages(['course_id' => ['The course has no currency and the platform currency is not set.']]);
        }

        return $currency;
    }

    /**
     * Checks a schedule and returns it in order with a sequence number on each item.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{sequence: int, amount_minor: int, due_on: string, description: ?string}>
     */
    private function checkedItems(array $items, Course $course, string $currency): array
    {
        $fee = self::feeMinor($course);
        if ($fee <= 0) {
            throw ValidationException::withMessages(['course_id' => ['A free course has no fee to split into installments.']]);
        }

        $count = count($items);
        if ($count < self::MIN_ITEMS || $count > self::MAX_ITEMS) {
            throw ValidationException::withMessages(['items' => ['A plan needs between ' . self::MIN_ITEMS . ' and ' . self::MAX_ITEMS . ' installments.']]);
        }

        $clean = [];
        $previous = null;
        foreach (array_values($items) as $index => $item) {
            $due = Carbon::parse((string) $item['due_on'])->startOfDay();
            if ($previous !== null && ! $due->gt($previous)) {
                throw ValidationException::withMessages(["items.{$index}.due_on" => ['Due dates must be in strictly increasing order.']]);
            }
            $previous = $due;

            $clean[] = [
                'sequence' => $index + 1,
                'amount_minor' => (int) $item['amount_minor'],
                'due_on' => $due->toDateString(),
                'description' => isset($item['description']) && $item['description'] !== '' ? (string) $item['description'] : null,
            ];
        }

        $sum = array_sum(array_column($clean, 'amount_minor'));
        if ($sum !== $fee) {
            throw ValidationException::withMessages(['items' => [
                "The installments add up to {$sum} but the course fee is {$fee} (in minor units of {$currency}).",
            ]]);
        }

        return $clean;
    }

    /** @param  list<array{sequence: int, amount_minor: int, due_on: string, description: ?string}>  $items */
    private function writeItems(InstallmentPlan $plan, array $items): void
    {
        foreach ($items as $item) {
            InstallmentPlanItem::query()->create(['plan_id' => $plan->id] + $item);
        }
    }
}
