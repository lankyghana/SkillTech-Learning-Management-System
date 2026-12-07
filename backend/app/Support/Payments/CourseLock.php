<?php

namespace App\Support\Payments;

use App\Models\Course;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Keeps a course's price and currency still while money is being priced against them.
 *
 * The lock is the course's own row:
 *  - editing a course (CourseController::update) takes it exclusively;
 *  - creating a payment, enrolling a student, settling a payment and issuing a schedule take it
 *    shared, so many of them run at once for the same course, but none runs while the course is
 *    being edited, and an edit waits for the ones running.
 *
 * The row is read by the locking statement itself. MySQL answers a locking read with the latest
 * committed row, not with the transaction's snapshot, so what a caller gets back is the price and
 * currency as they are at that moment, and they stay so until its transaction ends.
 *
 * THE LOCK ORDER of every transaction that handles money:
 *
 *     student  ->  enrollment intent  ->  platform currency (shared)  ->  course (shared)
 *                                   ->  payment / enrollment / schedule rows
 *
 * Issuing a schedule then locks the installment plan shared, last; plan edits lock only the plan.
 *
 * A step may be missing; the order of the ones present never changes. The course comes last of the
 * shared locks because it is the narrowest one: a course edit takes the course row and nothing
 * else (no student, no platform currency), and a currency change takes the platform row and
 * nothing else, so neither can be one end of a cycle. Rows below the course (the payment, the
 * enrollment) are only ever taken after it, or by transactions that take no course lock at all.
 *
 * A caller must not call the payment provider, or anything else slow, while holding this lock.
 * The payment flow opens its checkout between two transactions, and checks again in the second
 * (BALANCE_CHANGED) that the price and currency did not change in between.
 */
final class CourseLock
{
    /**
     * Locks the course shared, inside a transaction, and returns it as it is now.
     *
     * @throws ModelNotFoundException when there is no such course
     */
    public static function shared(int|string $courseId): Course
    {
        return Course::query()->whereKey($courseId)->sharedLock()->first()
            ?? throw (new ModelNotFoundException)->setModel(Course::class, [$courseId]);
    }

    /** Like shared(), but null when there is no such course. */
    public static function sharedOrNull(int|string|null $courseId): ?Course
    {
        return $courseId === null ? null : Course::query()->whereKey($courseId)->sharedLock()->first();
    }

    /**
     * Locks the course exclusively, inside a transaction, and returns it as it is now.
     *
     * @throws ModelNotFoundException when there is no such course
     */
    public static function exclusive(int|string $courseId): Course
    {
        return Course::query()->whereKey($courseId)->lockForUpdate()->first()
            ?? throw (new ModelNotFoundException)->setModel(Course::class, [$courseId]);
    }
}
