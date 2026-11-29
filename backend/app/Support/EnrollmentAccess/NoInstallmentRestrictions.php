<?php

namespace App\Support\EnrollmentAccess;

use App\Models\Course;
use App\Models\Enrollment;

final class NoInstallmentRestrictions implements InstallmentEligibilityContract
{
    public function blockingPayload(Enrollment $enrollment, Course $course): ?array
    {
        return null;
    }
}
