<?php

use App\Http\Controllers\Api\AdminActivationController;
use App\Http\Controllers\Api\AdminMetricsController;
use App\Http\Controllers\Api\AssignmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BalanceController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\CourseFileController;
use App\Http\Controllers\Api\CourseResourcesController;
use App\Http\Controllers\Api\CourseSessionsController;
use App\Http\Controllers\Api\CurriculumController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\EnrollmentPricingController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentGatewayController;
use App\Http\Controllers\Api\PlatformSettingsController;
use App\Http\Controllers\Api\SessionsController;
use App\Http\Controllers\Api\StudentAssignmentController;
use App\Http\Controllers\Api\StudentCoursesController;
use App\Http\Controllers\Api\StudentDashboardController;
use App\Http\Controllers\Api\SubmissionController;
use App\Http\Controllers\Api\UserController;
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

// Public course listing
Route::get('/courses', [CourseController::class, 'index']);
Route::get('/courses/featured', [CourseController::class, 'featured']);
Route::get('/courses/{slugOrId}', [CourseController::class, 'show']);
Route::get('/courses/{id}/curriculum', [CurriculumController::class, 'show']);

// Public platform settings (safe subset)
Route::get('/platform-settings', [PlatformSettingsController::class, 'show']);

// Onboarding payments
Route::post('/enrollment/quote', [EnrollmentPricingController::class, 'quote']);
Route::post('/payments/initiate', [PaymentController::class, 'initiate'])->middleware('throttle:payments');
Route::post('/payments/verify', [PaymentController::class, 'verify'])->middleware('throttle:payments');
Route::post('/webhooks/paystack', [WebhookController::class, 'paystack'])->middleware('throttle:webhooks');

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
    });

    // Course resources: enrolled students, the course instructor and administrators.
    Route::get('/courses/{courseId}/resources', [CourseResourcesController::class, 'index'])
        ->middleware(['permission:course.resources.read', 'enrollment.content.access:course,courseId']);

    Route::middleware(['permission:portal.student'])->group(function () {
        // Dashboards
        Route::get('/student/dashboard', StudentDashboardController::class);
        Route::get('/enrollment-status/{courseId}', [EnrollmentController::class, 'status'])
            ->middleware('permission:enrollment.read.self');
        Route::get('/student/enrollments', [EnrollmentController::class, 'studentIndex'])
            ->middleware('permission:enrollment.read.self');
        Route::get('/student/payments', [PaymentController::class, 'studentIndex'])
            ->middleware('permission:financial.read.self');
        Route::get('/student/submissions/{id}', [SubmissionController::class, 'show'])
            ->middleware('permission:submission.read.self');

        // Assignments (student access)
        Route::get('/student/assignments', [StudentAssignmentController::class, 'index'])
            ->middleware('permission:assignment.read.self');
        Route::get('/student/assignments/{id}', [StudentAssignmentController::class, 'show'])
            ->middleware('permission:assignment.read.self');
        Route::post('/student/assignments/{assignmentId}/submissions', [SubmissionController::class, 'store'])
            ->middleware('permission:submission.create.self');

        // Student courses
        Route::get('/student/courses', [StudentCoursesController::class, 'index'])
            ->middleware('permission:course.content.read');
        Route::get('/student/courses/{courseId}/dashboard', [StudentCoursesController::class, 'dashboard'])
            ->middleware(['permission:course.content.read', 'enrollment.content.access:course,courseId']);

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

    Route::middleware(['permission:teaching.manage'])->group(function () {
        // File uploads (images, attachments)
        Route::post('/uploads', [\App\Http\Controllers\Api\UploadController::class, 'store']);

        // Course management (instructors & admins)
        Route::post('/courses', [CourseController::class, 'store']);
        Route::put('/courses/{id}', [CourseController::class, 'update']);

        // Assignment routes
        Route::get('/assignments', [AssignmentController::class, 'index']);
        Route::post('/assignments', [AssignmentController::class, 'store']);
        Route::get('/assignments/{id}', [AssignmentController::class, 'show']);
        Route::put('/assignments/{id}', [AssignmentController::class, 'update']);
        Route::delete('/assignments/{id}', [AssignmentController::class, 'destroy']);
        Route::get('/assignments/{id}/submissions', [AssignmentController::class, 'submissions']);

        // Submission routes
        Route::post('/submissions/{id}/grade', [SubmissionController::class, 'grade']);
    });

    Route::middleware(['permission:admin.manage'])->group(function () {
        // Certificates
        Route::get('/admin/certificates', [CertificateController::class, 'adminIndex']);
        Route::post('/admin/certificates/issue', [CertificateController::class, 'issue']);
        Route::get('/admin/certificates/{id}/pdf', [CertificateController::class, 'downloadAdmin']);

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

        // Enrollment routes (admin oversight)
        Route::apiResource('enrollments', EnrollmentController::class);

        // Payments (admin management)
        Route::get('/payments', [PaymentController::class, 'index']);

        // Admin dashboard metrics
        Route::get('/admin/metrics', [AdminMetricsController::class, 'index']);

        // Payment gateway configuration
        Route::get('/payment-gateway', [PaymentGatewayController::class, 'show']);
        Route::put('/payment-gateway', [PaymentGatewayController::class, 'update']);

        // Platform settings
        Route::put('/platform-settings/currency', [PlatformSettingsController::class, 'updateCurrency']);
        Route::put('/platform-settings/enrollment-fee', [PlatformSettingsController::class, 'updateEnrollmentFee']);
    });
});
