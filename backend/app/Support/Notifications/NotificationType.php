<?php

namespace App\Support\Notifications;

/**
 * Every event that may raise a notification, and which roles may receive it (#7). A new event is
 * added here first and listed in docs/NOTIFICATIONS.md; a test keeps the two in step.
 */
enum NotificationType: string
{
    case AssignmentPublished = 'assignment.published';
    case QuizPublished = 'quiz.published';
    case GradeReleased = 'grade.released';
    case AnnouncementPublished = 'announcement.published';
    case PaymentDueSoon = 'payment.due_soon';
    case PaymentOverdue = 'payment.overdue';
    case SubmissionReceived = 'submission.received';
    case QuizAwaitingReview = 'quiz.awaiting_review';
    case StudentEnrolled = 'enrollment.created';
    case CourseAssigned = 'course.assigned';
    case PaymentReviewRequired = 'payment.review_required';
    case AdminMessage = 'admin.message';
    case SessionScheduled = 'session.scheduled';

    /** @return list<string> */
    public function audience(): array
    {
        return match ($this) {
            self::AssignmentPublished,
            self::QuizPublished,
            self::GradeReleased,
            self::PaymentDueSoon,
            self::PaymentOverdue,
            self::SessionScheduled => ['student'],
            self::SubmissionReceived,
            self::QuizAwaitingReview,
            self::StudentEnrolled,
            self::CourseAssigned => ['instructor'],
            self::PaymentReviewRequired => ['admin'],
            self::AnnouncementPublished,
            self::AdminMessage => ['student', 'instructor', 'admin'],
        };
    }

    /**
     * Types an instructor receives about one course. They carry `course_id`, and an instructor
     * reads them only while they still teach that course.
     *
     * @return list<string>
     */
    public static function courseScoped(): array
    {
        return [self::SubmissionReceived->value, self::QuizAwaitingReview->value, self::StudentEnrolled->value];
    }

    /** @return list<string> the types an account with this role may receive and read */
    public static function valuesFor(string $role): array
    {
        return array_values(array_map(
            fn (self $type) => $type->value,
            array_filter(self::cases(), fn (self $type) => in_array($role, $type->audience(), true)),
        ));
    }
}
