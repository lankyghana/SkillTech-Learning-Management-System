<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'full_name',
        'avatar_url',
        'role',
        'status',
        'has_active_enrollment',
        'phone',
        'bio',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'has_active_enrollment' => 'boolean',
        ];
    }

    public function isAdmin(): bool
    {
        // The stored role is the only source of admin rights. ADMIN_EMAILS never grants them.
        return $this->role === 'admin';
    }

    /**
     * An existing administrator on the env allowlist cannot be demoted through user management.
     */
    public function isProtectedAdmin(): bool
    {
        return $this->isAdmin() && $this->isEnvAdmin();
    }

    /**
     * True when the account carries a status outside the normal onboarding ones,
     * meaning it was restricted administratively. Payments must not change such a status.
     */
    public function isAccountRestricted(): bool
    {
        return ! in_array((string) $this->status, ['', 'pending', 'active'], true);
    }

    /**
     * Protected administrator addresses (config/admin.php). Set with either:
     * - ADMIN_EMAILS="a@b.com,c@d.com"
     * - ADMIN_EMAIL="a@b.com" (legacy/single)
     */
    public static function adminEmailAllowlist(): array
    {
        $raw = trim((string) config('admin.protected_emails'));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($email) => strtolower(trim((string) $email)),
            preg_split('/\s*,\s*/', $raw) ?: []
        )));
    }

    public function isEnvAdmin(): bool
    {
        $email = strtolower((string) $this->email);
        if ($email === '') {
            return false;
        }

        return in_array($email, self::adminEmailAllowlist(), true);
    }

    public function isInstructor(): bool
    {
        return $this->role === 'instructor';
    }

    public function isStudent(): bool
    {
        return $this->role === 'student';
    }

    /** The student's enrolments (#17). */
    public function enrollments()
    {
        return $this->hasMany(Enrollment::class, 'student_id');
    }

    /** Courses the student is actively enrolled in (#17, STU-001). */
    public function enrolledCourses()
    {
        return $this->belongsToMany(Course::class, 'enrollments', 'student_id', 'course_id')
            ->withPivot(['id', 'cohort_id', 'status', 'payment_status'])
            ->wherePivot('status', Enrollment::STATUS_ACTIVE);
    }

    /** The instructor's course assignments, past and present (#17). */
    public function courseAssignments()
    {
        return $this->hasMany(CourseInstructor::class, 'instructor_id');
    }

    /** Courses the instructor is assigned to today (#17, INS-003). */
    public function taughtCourses()
    {
        $today = now()->toDateString();

        return $this->belongsToMany(Course::class, 'course_instructors', 'instructor_id', 'course_id')
            ->withPivot(['id', 'role', 'starts_on', 'ends_on'])
            ->wherePivot('starts_on', '<=', $today)
            ->where(fn ($query) => $query->whereNull('course_instructors.ends_on')
                ->orWhere('course_instructors.ends_on', '>=', $today));
    }

    /** The student's payments (#18). */
    public function payments()
    {
        return $this->hasMany(Payment::class, 'student_id');
    }

    /** Restrictions on the student, past and present, account-wide and per enrolment (#18). */
    public function restrictions()
    {
        return $this->hasMany(Restriction::class);
    }

    /** Restrictions in force now (#18). */
    public function activeRestrictions()
    {
        return $this->restrictions()->whereNull('released_at');
    }
}
