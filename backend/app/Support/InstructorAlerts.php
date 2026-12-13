<?php

namespace App\Support;

use App\Models\Course;
use App\Models\User;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Throwable;

/**
 * What the instructors of a course are told about activity in it (#76). Only instructors with a
 * current assignment to that course are told, and only the student's name is given: nothing about
 * their payment is part of any of it.
 */
final class InstructorAlerts
{
    /** A student has joined the course. Raised inside the transaction that enrols them. */
    public static function studentEnrolled(Course $course, User $student): void
    {
        // Telling an instructor must never undo an enrolment or a payment.
        try {
            $name = $student->name;

            Notifier::sendGrouped(
                CourseMembers::instructors((string) $course->id)->get(),
                NotificationType::StudentEnrolled,
                $course,
                fn (int $count) => $count === 1
                    ? ['New student in ' . $course->title, $name . ' enrolled.']
                    : ["{$count} new students in " . $course->title, "{$count} students have enrolled."],
                link: '/instructor/courses/' . $course->id . '/students',
                extra: ['course_id' => (string) $course->id],
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
