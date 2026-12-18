<?php

use App\Http\Controllers\Api\Admin\AnnouncementController;
use App\Http\Controllers\Api\Admin\AuditLogController;
use App\Http\Controllers\Api\Admin\CohortController;
use App\Http\Controllers\Api\Admin\CourseInstructorController;
use App\Http\Controllers\Api\Admin\DiscountCodeController;
use App\Http\Controllers\Api\Admin\EnrollmentInstallmentController;
use App\Http\Controllers\Api\Admin\EnrollmentManagementController;
use App\Http\Controllers\Api\Admin\InstallmentPlanController;
use App\Http\Controllers\Api\Admin\NoticeController;
use App\Http\Controllers\Api\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Api\Admin\PaymentManagementController;
use App\Http\Controllers\Api\Admin\RestrictionController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\SessionController;
use App\Http\Controllers\Api\Admin\SettingsController;
use App\Http\Controllers\Api\Admin\UserDirectoryController;
use App\Http\Controllers\Api\AdminActivationController;
use App\Http\Controllers\Api\AdminMetricsController;
use App\Http\Controllers\Api\AssignmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BalanceController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\CourseFileController;
use App\Http\Controllers\Api\CourseMaterialsController;
use App\Http\Controllers\Api\CourseResourcesController;
use App\Http\Controllers\Api\CourseSessionsController;
use App\Http\Controllers\Api\CurriculumController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\EnrollmentPricingController;
use App\Http\Controllers\Api\FreeEnrollmentController;
use App\Http\Controllers\Api\InstructorAnnouncementController;
use App\Http\Controllers\Api\InstructorCoursesController;
use App\Http\Controllers\Api\InstructorCurriculumController;
use App\Http\Controllers\Api\InstructorDashboardController;
use App\Http\Controllers\Api\InstructorRosterController;
use App\Http\Controllers\Api\LessonCompletionController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentGatewayController;
use App\Http\Controllers\Api\PlatformSettingsController;
use App\Http\Controllers\Api\QuizAssessmentController;
use App\Http\Controllers\Api\QuizAuthoringController;
use App\Http\Controllers\Api\SessionsController;
use App\Http\Controllers\Api\StudentAnnouncementsController;
use App\Http\Controllers\Api\StudentAssignmentController;
use App\Http\Controllers\Api\StudentCoursesController;
use App\Http\Controllers\Api\StudentDashboardController;
use App\Http\Controllers\Api\StudentInstallmentController;
use App\Http\Controllers\Api\StudentNoticesController;
use App\Http\Controllers\Api\StudentQuizController;
use App\Http\Controllers\Api\StudentRestrictionsController;
use App\Http\Controllers\Api\StudentResultsController;
use App\Http\Controllers\Api\SubmissionController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserPasswordController;
use App\Http\Controllers\Api\UserProfileController;
use App\Http\Controllers\Api\WebhookController;
use Illuminate\Support\Facades\Route;

// Public routes
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth');
// Sign-in attempts are limited inside the controller (LoginThrottle).
Route::post('/login', [AuthController::class, 'login']);
Route::get('/admin/check', [AuthController::class, 'checkAdmin']);
Route::post('/password/reset-request', [PasswordResetController::class, 'sendLink'])
    ->middleware('throttle:reset-requests');
Route::post('/password/reset', [PasswordResetController::class, 'reset'])
    ->middleware('throttle:account-links');
Route::post('/admin-invitations/accept', [AdminActivationController::class, 'accept'])
    ->middleware('throttle:account-links');
Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])
    ->middleware('throttle:verification-requests');
Route::post('/email/verify', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:account-links');

// Public course listing
Route::get('/courses', [CourseController::class, 'index']);
Route::get('/courses/{slugOrId}', [CourseController::class, 'show']);
Route::get('/courses/{id}/curriculum', [CurriculumController::class, 'show']);

// Public platform settings (safe subset)
Route::get('/platform-settings', [PlatformSettingsController::class, 'show']);

// Onboarding payments
Route::post('/enrollment/quote', [EnrollmentPricingController::class, 'quote']);
// A free course is enrolled in without a payment. Public like the payment routes, because a new
// student has an enrolment intent and no session yet. The intent names the student; no session is
// created.
Route::post('/enrollment/free', [FreeEnrollmentController::class, 'store'])->middleware('throttle:payments');
Route::post('/payments/initiate', [PaymentController::class, 'initiate'])->middleware('throttle:payments');
Route::post('/payments/verify', [PaymentController::class, 'verify'])->middleware('throttle:payments');
// One route per provider that sends notifications; the address is the one registered with it.
Route::post('/webhooks/paystack', [WebhookController::class, 'handle'])->defaults('gateway', 'paystack')->middleware('throttle:webhooks');

// Private files. Not public: each controller requires a bearer token or a signed link and checks
// the user's entitlement on every request. They have their own rate limit.
Route::withoutMiddleware('throttle:api')->middleware('throttle:downloads')->group(function () {
    Route::get('/resources/{resourceId}/download', [CourseResourcesController::class, 'download'])
        ->whereUuid('resourceId')
        ->name('resources.download');
    Route::get('/course-files/{courseId}/legacy/{path}', [CourseFileController::class, 'legacy'])
        ->whereUuid('courseId')
        ->where('path', 'uploads/.+')
        ->name('course-files.legacy');
    Route::get('/course-files/{courseId}/{name}', [CourseFileController::class, 'show'])
        ->whereUuid('courseId')
        ->name('course-files.show');
    Route::get('/submission-files/{fileId}/download', [SubmissionController::class, 'download'])
        ->whereUuid('fileId')
        ->name('submission-files.download');
});

// Ending a session is allowed whatever the state of the account.
Route::post('/logout', [AuthController::class, 'logout'])
    ->middleware(['auth:sanctum', 'permission:account.self']);

// Protected routes
Route::middleware(['auth:sanctum', 'active.enrollment'])->group(function () {
    // Auth routes
    Route::middleware('permission:account.self')->group(function () {
        Route::get('/user', [AuthController::class, 'user']);
        Route::post('/user/profile', [UserProfileController::class, 'update']);
        // The signed-in account's own password. No user id: it can only ever be the caller's.
        Route::post('/user/password', [UserPasswordController::class, 'update'])->middleware('throttle:password-change');
    });

    // The signed-in account's own notifications, in every portal (#7).
    Route::middleware('permission:notification.self')->group(function () {
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->whereUuid('id');
        Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->whereUuid('id');
    });

    // Course resources: enrolled students, the course instructor and administrators.
    Route::get('/courses/{courseId}/resources', [CourseResourcesController::class, 'index'])
        ->middleware(['permission:course.resources.read', 'enrollment.content.access:course,courseId']);

    Route::middleware(['permission:portal.student'])->group(function () {
        // Dashboards
        Route::get('/student/dashboard', StudentDashboardController::class);
        // Live announcements addressed to this student (#40).
        Route::get('/student/announcements', StudentAnnouncementsController::class);
        Route::get('/student/results', StudentResultsController::class)
            ->middleware('permission:assignment.read.self');
        Route::get('/enrollment-status/{courseId}', [EnrollmentController::class, 'status'])
            ->middleware('permission:enrollment.read.self');
        Route::get('/student/enrollments', [EnrollmentController::class, 'studentIndex'])
            ->middleware('permission:enrollment.read.self');
        // The student's own installment schedule (#43); readable while restricted, like payments.
        Route::get('/student/enrollments/{enrollment}/installments', StudentInstallmentController::class)
            ->middleware('permission:financial.read.self')->whereUuid('enrollment');
        Route::get('/student/payments', [PaymentController::class, 'studentIndex'])
            ->middleware('permission:financial.read.self');
        // Which courses are paused and why (#63); readable while restricted, like payments.
        Route::get('/student/restrictions', StudentRestrictionsController::class)
            ->middleware('permission:financial.read.self');
        // Notices on the student's own account (#62); readable while a course is paused.
        Route::get('/student/notices', StudentNoticesController::class)
            ->middleware('permission:notice.read.self');
        Route::get('/student/submissions/{id}', [SubmissionController::class, 'show'])
            ->middleware('permission:submission.read.self');

        // Assignments (student access)
        Route::get('/student/assignments', [StudentAssignmentController::class, 'index'])
            ->middleware('permission:assignment.read.self');
        Route::get('/student/assignments/{id}', [StudentAssignmentController::class, 'show'])
            ->middleware('permission:assignment.read.self');
        Route::post('/student/assignments/{assignmentId}/submissions', [SubmissionController::class, 'store'])
            ->middleware('permission:submission.create.self');

        // Taking quizzes (#58): the student's own attempts only, with the server's clock.
        Route::middleware('permission:quiz.take.self')->group(function () {
            Route::get('/student/quizzes', [StudentQuizController::class, 'index']);
            Route::get('/student/quizzes/{id}', [StudentQuizController::class, 'show'])->whereUuid('id');
            Route::post('/student/quizzes/{id}/attempts', [StudentQuizController::class, 'start'])->whereUuid('id');
            Route::get('/student/quiz-attempts/{id}', [StudentQuizController::class, 'attempt'])->whereUuid('id');
            Route::put('/student/quiz-attempts/{id}/answers', [StudentQuizController::class, 'saveAnswers'])->whereUuid('id');
            Route::post('/student/quiz-attempts/{id}/submit', [StudentQuizController::class, 'submit'])->whereUuid('id');
        });

        // Student courses
        Route::get('/student/courses', [StudentCoursesController::class, 'index'])
            ->middleware('permission:course.content.read');
        Route::get('/student/courses/{courseId}/dashboard', [StudentCoursesController::class, 'dashboard'])
            ->middleware(['permission:course.content.read', 'enrollment.content.access:course,courseId']);

        // Lesson completion (#55). Marks the signed-in student's own lesson; repeatable.
        Route::put('/student/courses/{courseId}/lessons/{lessonId}/completion', [LessonCompletionController::class, 'complete'])
            ->middleware(['permission:course.content.read', 'enrollment.content.access:course,courseId'])->whereUuid(['courseId', 'lessonId']);
        Route::delete('/student/courses/{courseId}/lessons/{lessonId}/completion', [LessonCompletionController::class, 'uncomplete'])
            ->middleware(['permission:course.content.read', 'enrollment.content.access:course,courseId'])->whereUuid(['courseId', 'lessonId']);

        // Balance summary (for pay-balance screen)
        Route::get('/courses/{courseId}/balance-summary', [BalanceController::class, 'summary'])
            ->middleware('permission:financial.read.self');

        // Course sessions (student access)
        Route::get('/courses/{courseId}/sessions', [CourseSessionsController::class, 'index'])
            ->middleware(['permission:course.content.read', 'enrollment.content.access:course,courseId']);
        Route::get('/sessions/{sessionId}', [SessionsController::class, 'show'])
            ->middleware(['permission:course.content.read', 'enrollment.content.access:session,sessionId']);

        // Certificates
        Route::get('/student/certificates', [CertificateController::class, 'studentIndex'])
            ->middleware('permission:certificate.read.self');
        Route::get('/student/certificates/{id}/pdf', [CertificateController::class, 'downloadStudent'])
            ->middleware('permission:certificate.read.self');
    });

    // The instructor's dashboard and own courses: only those with a current assignment (#65, #66).
    Route::middleware(['permission:portal.instructor'])->group(function () {
        Route::get('/instructor/dashboard', InstructorDashboardController::class);
        Route::get('/instructor/courses', [InstructorCoursesController::class, 'index']);
        Route::get('/instructor/courses/{id}', [InstructorCoursesController::class, 'show'])->whereUuid('id');
        Route::get('/instructor/courses/{id}/students', [InstructorRosterController::class, 'index'])->whereUuid('id');
    });

    Route::middleware(['permission:teaching.manage'])->group(function () {
        // File uploads (images, attachments)
        Route::post('/uploads', [UploadController::class, 'store']);

        // Course management (instructors & admins)
        Route::post('/courses', [CourseController::class, 'store']);
        Route::put('/courses/{id}', [CourseController::class, 'update']);

        // Learning materials (#67): administrators and the instructors assigned to the course.
        Route::get('/courses/{courseId}/materials', [CourseMaterialsController::class, 'index'])->whereUuid('courseId');
        Route::post('/courses/{courseId}/materials', [CourseMaterialsController::class, 'store'])->whereUuid('courseId');
        Route::put('/courses/{courseId}/materials/order', [CourseMaterialsController::class, 'reorder'])->whereUuid('courseId');
        Route::put('/courses/{courseId}/materials/{materialId}', [CourseMaterialsController::class, 'update'])->whereUuid(['courseId', 'materialId']);
        Route::post('/courses/{courseId}/materials/{materialId}/file', [CourseMaterialsController::class, 'replaceFile'])->whereUuid(['courseId', 'materialId']);
        Route::delete('/courses/{courseId}/materials/{materialId}', [CourseMaterialsController::class, 'destroy'])->whereUuid(['courseId', 'materialId']);

        // Modules and lessons (#68): drafts until published; removing archives instead of erasing.
        Route::get('/courses/{courseId}/modules', [InstructorCurriculumController::class, 'index'])->whereUuid('courseId');
        Route::post('/courses/{courseId}/modules', [InstructorCurriculumController::class, 'storeModule'])->whereUuid('courseId');
        Route::put('/courses/{courseId}/modules/order', [InstructorCurriculumController::class, 'reorderModules'])->whereUuid('courseId');
        Route::put('/courses/{courseId}/modules/{moduleId}', [InstructorCurriculumController::class, 'updateModule'])->whereUuid(['courseId', 'moduleId']);
        Route::delete('/courses/{courseId}/modules/{moduleId}', [InstructorCurriculumController::class, 'destroyModule'])->whereUuid(['courseId', 'moduleId']);
        Route::post('/courses/{courseId}/modules/{moduleId}/lessons', [InstructorCurriculumController::class, 'storeLesson'])->whereUuid(['courseId', 'moduleId']);
        Route::put('/courses/{courseId}/modules/{moduleId}/lessons/order', [InstructorCurriculumController::class, 'reorderLessons'])->whereUuid(['courseId', 'moduleId']);
        Route::put('/courses/{courseId}/lessons/{lessonId}', [InstructorCurriculumController::class, 'updateLesson'])->whereUuid(['courseId', 'lessonId']);
        Route::delete('/courses/{courseId}/lessons/{lessonId}', [InstructorCurriculumController::class, 'destroyLesson'])->whereUuid(['courseId', 'lessonId']);

        // Course announcements from the instructors who teach the course (#75).
        Route::get('/courses/{courseId}/announcements', [InstructorAnnouncementController::class, 'index'])->whereUuid('courseId');
        Route::post('/courses/{courseId}/announcements', [InstructorAnnouncementController::class, 'store'])->whereUuid('courseId');
        Route::put('/announcements/{id}', [InstructorAnnouncementController::class, 'update'])->whereUuid('id');
        Route::post('/announcements/{id}/publish', [InstructorAnnouncementController::class, 'publish'])->whereUuid('id');
        Route::post('/announcements/{id}/unpublish', [InstructorAnnouncementController::class, 'unpublish'])->whereUuid('id');
        Route::post('/announcements/{id}/archive', [InstructorAnnouncementController::class, 'archive'])->whereUuid('id');

        // Assignment routes
        Route::get('/assignments', [AssignmentController::class, 'index']);
        Route::post('/assignments', [AssignmentController::class, 'store']);
        Route::get('/assignments/{id}', [AssignmentController::class, 'show']);
        Route::put('/assignments/{id}', [AssignmentController::class, 'update']);
        Route::delete('/assignments/{id}', [AssignmentController::class, 'destroy']);
        Route::get('/assignments/{id}/submissions', [AssignmentController::class, 'submissions']);
        // Lifecycle, missing work and grade release (#69, #70, #71).
        Route::post('/assignments/{id}/publish', [AssignmentController::class, 'publish'])->whereUuid('id');
        Route::post('/assignments/{id}/close', [AssignmentController::class, 'close'])->whereUuid('id');
        Route::post('/assignments/{id}/archive', [AssignmentController::class, 'archive'])->whereUuid('id');
        Route::get('/assignments/{id}/missing', [AssignmentController::class, 'missing'])->whereUuid('id');
        Route::post('/assignments/{id}/grades/release', [AssignmentController::class, 'releaseGrades'])->whereUuid('id');

        // Quiz authoring (#72): drafts until published; administrators and the assigned instructors.
        Route::get('/courses/{courseId}/quizzes', [QuizAuthoringController::class, 'index'])->whereUuid('courseId');
        Route::post('/courses/{courseId}/quizzes', [QuizAuthoringController::class, 'store'])->whereUuid('courseId');
        Route::get('/quizzes/{id}', [QuizAuthoringController::class, 'show'])->whereUuid('id');
        Route::put('/quizzes/{id}', [QuizAuthoringController::class, 'update'])->whereUuid('id');
        Route::delete('/quizzes/{id}', [QuizAuthoringController::class, 'destroy'])->whereUuid('id');
        Route::post('/quizzes/{id}/publish', [QuizAuthoringController::class, 'publish'])->whereUuid('id');
        Route::post('/quizzes/{id}/unpublish', [QuizAuthoringController::class, 'unpublish'])->whereUuid('id');
        Route::post('/quizzes/{id}/questions', [QuizAuthoringController::class, 'storeQuestion'])->whereUuid('id');
        Route::put('/quizzes/{id}/questions/order', [QuizAuthoringController::class, 'reorderQuestions'])->whereUuid('id');
        Route::put('/quizzes/{id}/questions/{questionId}', [QuizAuthoringController::class, 'updateQuestion'])->whereUuid(['id', 'questionId']);
        Route::delete('/quizzes/{id}/questions/{questionId}', [QuizAuthoringController::class, 'destroyQuestion'])->whereUuid(['id', 'questionId']);

        // Quiz assessment (#73): attempts, marking the questions that need a person, releasing results.
        Route::get('/quizzes/{id}/attempts', [QuizAssessmentController::class, 'index'])->whereUuid('id');
        Route::post('/quizzes/{id}/results/release', [QuizAssessmentController::class, 'release'])->whereUuid('id');
        Route::get('/quiz-attempts/{id}', [QuizAssessmentController::class, 'show'])->whereUuid('id');
        Route::post('/quiz-attempts/{id}/marks', [QuizAssessmentController::class, 'mark'])->whereUuid('id');

        // Submission routes
        Route::post('/submissions/{id}/grade', [SubmissionController::class, 'grade']);
        Route::post('/submissions/{id}/grade/release', [SubmissionController::class, 'release'])->whereUuid('id');
    });

    Route::middleware(['permission:admin.manage'])->group(function () {
        // Certificates
        Route::get('/admin/certificates', [CertificateController::class, 'adminIndex']);
        Route::post('/admin/certificates/issue', [CertificateController::class, 'issue']);
        Route::get('/admin/certificates/{id}/pdf', [CertificateController::class, 'downloadAdmin']);

        // Finding accounts and reading one in full (#29): paginated and read only.
        Route::get('/admin/users', [UserDirectoryController::class, 'index']);
        Route::get('/admin/users/{id}', [UserDirectoryController::class, 'show']);

        // User management
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::get('/users/{id}', [UserController::class, 'show']);
        Route::put('/users/{id}', [UserController::class, 'update']);
        Route::put('/users/{id}/role', [UserController::class, 'updateRole']);
        Route::post('/users/bulk-role', [UserController::class, 'bulkRole']);
        Route::get('/users/{id}/enrollments', [UserController::class, 'enrollments']);
        Route::delete('/users/{id}', [UserController::class, 'destroy']);
        Route::post('/users/{id}/deactivate', [UserController::class, 'deactivate']);
        Route::post('/users/{id}/reactivate', [UserController::class, 'reactivate']);
        Route::delete('/users/{id}/admin-invitation', [UserController::class, 'cancelInvitation']);

        // Course deletion is for administrators only
        Route::delete('/courses/{id}', [CourseController::class, 'destroy']);

        // Admin course views & curriculum upsert
        Route::get('/admin/courses', [CourseController::class, 'adminIndex']);
        Route::get('/admin/courses/{id}', [CourseController::class, 'adminShow']);
        Route::post('/admin/courses/{id}/curriculum', [CurriculumController::class, 'upsert']);

        // Instructor assignments to courses, with a period (#37). Ended, never deleted.
        Route::get('/admin/instructors', [CourseInstructorController::class, 'instructors']);
        Route::get('/admin/courses/{courseId}/instructors', [CourseInstructorController::class, 'index'])->whereUuid('courseId');
        Route::post('/admin/courses/{courseId}/instructors', [CourseInstructorController::class, 'store'])->whereUuid('courseId');
        Route::put('/admin/course-instructors/{id}', [CourseInstructorController::class, 'update'])->whereUuid('id');
        Route::post('/admin/course-instructors/{id}/end', [CourseInstructorController::class, 'end'])->whereUuid('id');

        // Live sessions: list, schedule and change them; cancelled, never deleted. Students read them
        // through /courses/{courseId}/sessions and /sessions/{sessionId}.
        Route::get('/admin/session-courses', [SessionController::class, 'courses']);
        Route::get('/admin/sessions', [SessionController::class, 'index']);
        Route::post('/admin/sessions', [SessionController::class, 'store']);
        Route::put('/admin/sessions/{id}', [SessionController::class, 'update'])->whereUuid('id');

        // Cohorts (#34): archived, never deleted. The DELETE removes a course link, not a record.
        Route::get('/admin/cohorts', [CohortController::class, 'index']);
        Route::post('/admin/cohorts', [CohortController::class, 'store']);
        Route::get('/admin/cohorts/{id}', [CohortController::class, 'show'])->whereUuid('id');
        Route::put('/admin/cohorts/{id}', [CohortController::class, 'update'])->whereUuid('id');
        Route::post('/admin/cohorts/{id}/activate', [CohortController::class, 'activate'])->whereUuid('id');
        Route::post('/admin/cohorts/{id}/archive', [CohortController::class, 'archive'])->whereUuid('id');
        Route::post('/admin/cohorts/{id}/courses', [CohortController::class, 'addCourse'])->whereUuid('id');
        Route::delete('/admin/cohorts/{id}/courses/{courseId}', [CohortController::class, 'removeCourse'])->whereUuid(['id', 'courseId']);
        Route::post('/admin/cohorts/{id}/enrollments', [CohortController::class, 'addEnrollments'])->whereUuid('id');
        Route::post('/admin/cohorts/{id}/enrollments/{enrollmentId}/remove', [CohortController::class, 'removeEnrollment'])->whereUuid(['id', 'enrollmentId']);

        // Enrollment management (admin oversight): list, detail, enrol, status change, guarded delete.
        Route::apiResource('enrollments', EnrollmentManagementController::class);
        Route::get('/enrollments/{enrollment}/installments', [EnrollmentInstallmentController::class, 'show']);
        Route::post('/enrollments/{enrollment}/installments', [EnrollmentInstallmentController::class, 'store']);

        // Installment plans
        Route::get('/admin/installment-plans', [InstallmentPlanController::class, 'index']);
        Route::post('/admin/installment-plans', [InstallmentPlanController::class, 'store']);
        Route::get('/admin/installment-plans/{id}', [InstallmentPlanController::class, 'show'])->whereUuid('id');
        Route::put('/admin/installment-plans/{id}', [InstallmentPlanController::class, 'update'])->whereUuid('id');
        Route::post('/admin/installment-plans/{id}/activate', [InstallmentPlanController::class, 'activate'])->whereUuid('id');
        Route::post('/admin/installment-plans/{id}/deactivate', [InstallmentPlanController::class, 'deactivate'])->whereUuid('id');

        // Discount codes: created, switched on and off, and reported on. Never deleted.
        Route::get('/admin/discount-codes', [DiscountCodeController::class, 'index']);
        Route::get('/admin/discount-codes/suggest', [DiscountCodeController::class, 'suggest']);
        Route::post('/admin/discount-codes', [DiscountCodeController::class, 'store']);
        Route::get('/admin/discount-codes/{id}', [DiscountCodeController::class, 'show'])->whereUuid('id');
        Route::put('/admin/discount-codes/{id}', [DiscountCodeController::class, 'update'])->whereUuid('id');
        Route::post('/admin/discount-codes/{id}/activate', [DiscountCodeController::class, 'activate'])->whereUuid('id');
        Route::post('/admin/discount-codes/{id}/deactivate', [DiscountCodeController::class, 'deactivate'])->whereUuid('id');
        Route::get('/admin/discount-codes/{id}/redemptions', [DiscountCodeController::class, 'redemptions'])->whereUuid('id');

        // Notices (to students) and announcements (broadcasts): lifecycle managed by administrators
        Route::get('/admin/notices', [NoticeController::class, 'index']);
        Route::post('/admin/notices', [NoticeController::class, 'store']);
        Route::get('/admin/notices/{id}', [NoticeController::class, 'show'])->whereUuid('id');
        Route::put('/admin/notices/{id}', [NoticeController::class, 'update'])->whereUuid('id');
        Route::post('/admin/notices/{id}/publish', [NoticeController::class, 'publish'])->whereUuid('id');
        Route::post('/admin/notices/{id}/unpublish', [NoticeController::class, 'unpublish'])->whereUuid('id');
        Route::post('/admin/notices/{id}/resolve', [NoticeController::class, 'resolve'])->whereUuid('id');
        Route::post('/admin/notices/{id}/archive', [NoticeController::class, 'archive'])->whereUuid('id');
        Route::delete('/admin/notices/{id}', [NoticeController::class, 'destroy'])->whereUuid('id');

        // Restricting and releasing a student's learning access (#33).
        Route::get('/admin/restrictions', [RestrictionController::class, 'index']);
        Route::post('/admin/restrictions', [RestrictionController::class, 'store']);
        Route::get('/admin/restrictions/{id}', [RestrictionController::class, 'show'])->whereUuid('id');
        Route::post('/admin/restrictions/{id}/release', [RestrictionController::class, 'release'])->whereUuid('id');
        Route::get('/admin/announcements', [AnnouncementController::class, 'index']);
        Route::post('/admin/announcements', [AnnouncementController::class, 'store']);
        Route::get('/admin/announcements/{id}', [AnnouncementController::class, 'show'])->whereUuid('id');
        Route::put('/admin/announcements/{id}', [AnnouncementController::class, 'update'])->whereUuid('id');
        Route::post('/admin/announcements/{id}/publish', [AnnouncementController::class, 'publish'])->whereUuid('id');
        Route::post('/admin/announcements/{id}/unpublish', [AnnouncementController::class, 'unpublish'])->whereUuid('id');
        Route::post('/admin/announcements/{id}/archive', [AnnouncementController::class, 'archive'])->whereUuid('id');

        // A notification written to one account (#7).
        Route::post('/admin/notifications', [AdminNotificationController::class, 'store']);

        // Audit trail: read only. There is deliberately no route that writes, changes or removes an entry.
        Route::get('/admin/audit-logs', [AuditLogController::class, 'index']);
        Route::get('/admin/audit-logs/events', [AuditLogController::class, 'events']);
        Route::get('/admin/audit-logs/{id}', [AuditLogController::class, 'show']);

        // Payments (admin management)
        Route::get('/admin/payments', [PaymentManagementController::class, 'index']);
        Route::get('/admin/payments/overview', [PaymentManagementController::class, 'overview']);
        Route::get('/admin/payments/outstanding', [PaymentManagementController::class, 'outstanding']);
        Route::get('/admin/payments/overdue-installments', [PaymentManagementController::class, 'overdueInstallments']);
        Route::get('/admin/payments/reconciliation', [PaymentManagementController::class, 'reconciliation']);
        Route::get('/admin/payments/{id}', [PaymentManagementController::class, 'show'])->whereUuid('id');
        Route::post('/admin/payments/{id}/review', [PaymentManagementController::class, 'review'])->whereUuid('id');
        Route::post('/admin/payments/{id}/reverify', [PaymentManagementController::class, 'reverify'])->whereUuid('id')->middleware('throttle:payments');
        // Records a refund already made in the provider (#44); nothing is sent to the provider.
        Route::post('/admin/payments/{id}/refunds', [PaymentManagementController::class, 'refund'])->whereUuid('id');
        Route::get('/users/{id}/payments', [PaymentManagementController::class, 'forStudent']);

        // Admin dashboard metrics
        Route::get('/admin/metrics', [AdminMetricsController::class, 'index']);

        // The roles, the permissions each holds and who may give which (#31). Read only.
        Route::get('/admin/roles', [RoleController::class, 'index']);

        // Payment gateway configuration
        Route::get('/payment-gateway', [PaymentGatewayController::class, 'show']);
        Route::put('/payment-gateway', [PaymentGatewayController::class, 'update']);

        // Editable platform settings (allow-listed, no credentials)
        Route::get('/admin/settings', [SettingsController::class, 'show']);
        Route::put('/admin/settings', [SettingsController::class, 'update']);

        // Platform settings
        Route::put('/platform-settings/currency', [PlatformSettingsController::class, 'updateCurrency']);
        Route::put('/platform-settings/enrollment-fee', [PlatformSettingsController::class, 'updateEnrollmentFee']);
    });
});
