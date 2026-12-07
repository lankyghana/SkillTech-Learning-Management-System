<?php

namespace App\Support\Payments;

use App\Models\User;

/**
 * One lock per student for everything that reads or changes that student's payments or
 * enrollment balances: the student's own row, locked for update.
 *
 * Take it as the first statement of the transaction. Two reasons:
 *  - MySQL (REPEATABLE READ) fixes what a transaction can see at its first ordinary read.
 *    A transaction that read before waiting for this lock would total payments without
 *    those confirmed while it waited.
 *  - One order keeps transactions from deadlocking each other: student, enrollment intent,
 *    platform currency (PlatformCurrencyLock), course (CourseLock), then payment and enrollment rows.
 *
 * Under this lock, find rows with ordinary reads and lock or update them by primary key.
 * Locking a search that matches nothing, or a range, also locks gaps that other students'
 * inserts need.
 */
class StudentPaymentLock
{
    public static function acquire(int|string $studentId): ?User
    {
        return User::query()->whereKey($studentId)->lockForUpdate()->first();
    }
}
