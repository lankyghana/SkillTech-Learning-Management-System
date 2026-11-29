<?php

namespace App\Support\EnrollmentAccess;

use App\Models\Course;
use App\Models\Enrollment;

interface InstallmentEligibilityContract
{
    public function blockingPayload(Enrollment $enrollment, Course $course): ?array;
}
