// Every page of the site, as routes. Kept apart from App so the router can also read this list before
// anything is drawn: lib/preloadRoute matches the address against it and starts the page's download early.
import { Navigate, Route } from 'react-router-dom'
import { lazyPage } from '@/lib/lazyPage'
import { PublicLayout } from '@/components/layouts/PublicLayout'
import { DashboardLayout } from '@/components/layouts/DashboardLayout'
import { AdminLayout } from '@/components/layouts/AdminLayout'
import { InstructorLayout } from '@/components/layouts/InstructorLayout'
import { ProtectedInstructorRoute } from '@/components/auth/ProtectedInstructorRoute'
import { ProtectedRoute } from '@/components/auth/ProtectedRoute'
import { AdminRoute } from '@/components/auth/AdminRoute'

// Instructor course-management pages
const CoursesList = lazyPage(() => import('@/pages/instructor/CoursesList'))
const CourseCreate = lazyPage(() => import('@/pages/instructor/CourseCreate'))
const CourseEdit = lazyPage(() => import('@/pages/instructor/CourseEdit'))
const CourseContent = lazyPage(() => import('@/pages/instructor/CourseContent'))

// Public Pages
const LandingPage = lazyPage(() => import('@/pages/public/LandingPage').then((m) => ({ default: m.LandingPage })))
const CourseCatalog = lazyPage(() => import('@/pages/public/CourseCatalog').then((m) => ({ default: m.CourseCatalog })))
const CourseDetails = lazyPage(() => import('@/pages/public/CourseDetails').then((m) => ({ default: m.CourseDetails })))
const Login = lazyPage(() => import('@/pages/auth/Login').then((m) => ({ default: m.Login })))
const Register = lazyPage(() => import('@/pages/auth/Register').then((m) => ({ default: m.Register })))
const AdminLogin = lazyPage(() => import('@/pages/auth/AdminLogin').then((m) => ({ default: m.AdminLogin })))
const InstructorLogin = lazyPage(() => import('@/pages/auth/InstructorLogin').then((m) => ({ default: m.InstructorLogin })))
const VerifyEmail = lazyPage(() => import('@/pages/auth/VerifyEmail').then((m) => ({ default: m.VerifyEmail })))
const ResetPassword = lazyPage(() => import('@/pages/auth/ResetPassword').then((m) => ({ default: m.ResetPassword })))
const ActivateAdmin = lazyPage(() => import('@/pages/auth/ActivateAdmin').then((m) => ({ default: m.ActivateAdmin })))
const PrivacyPolicy = lazyPage(() => import('@/pages/public/PrivacyPolicy').then((m) => ({ default: m.PrivacyPolicy })))
const About = lazyPage(() => import('@/pages/public/About').then((m) => ({ default: m.About })))
const HelpCenter = lazyPage(() => import('@/pages/public/HelpCenter').then((m) => ({ default: m.HelpCenter })))

// Onboarding Pages
const SelectCourse = lazyPage(() => import('@/pages/onboarding/SelectCourse').then((m) => ({ default: m.SelectCourse })))
const EnrollmentSuccess = lazyPage(() => import('@/pages/onboarding/EnrollmentSuccess').then((m) => ({ default: m.EnrollmentSuccess })))

// Student Dashboard Pages
const StudentDashboard = lazyPage(() => import('@/pages/student/Dashboard').then((m) => ({ default: m.StudentDashboard })))
const MyCourses = lazyPage(() => import('@/pages/student/MyCourses').then((m) => ({ default: m.MyCourses })))
const CourseDashboard = lazyPage(() => import('@/pages/student/CourseDashboard').then((m) => ({ default: m.CourseDashboard })))
const LessonView = lazyPage(() => import('@/pages/student/LessonView').then((m) => ({ default: m.LessonView })))
const LiveSession = lazyPage(() => import('@/pages/student/LiveSession').then((m) => ({ default: m.LiveSession })))
const Resources = lazyPage(() => import('@/pages/student/Resources').then((m) => ({ default: m.Resources })))
const Certificates = lazyPage(() => import('@/pages/student/Certificates').then((m) => ({ default: m.Certificates })))
const ProfileSettings = lazyPage(() => import('@/pages/student/ProfileSettings').then((m) => ({ default: m.ProfileSettings })))
const StudentAssignments = lazyPage(() => import('@/pages/student/Assignments'))
const StudentFees = lazyPage(() => import('@/pages/student/Fees'))
const StudentQuizzes = lazyPage(() => import('@/pages/student/Quizzes'))
const StudentQuizDetails = lazyPage(() => import('@/pages/student/QuizDetails'))
const StudentQuizAttempt = lazyPage(() => import('@/pages/student/QuizAttempt'))
const StudentResults = lazyPage(() => import('@/pages/student/Results'))
const StudentNotices = lazyPage(() => import('@/pages/student/Notices'))
const AssignmentView = lazyPage(() => import('@/pages/student/AssignmentView'))
const CourseStartsSoon = lazyPage(() => import('@/pages/student/CourseStartsSoon').then((m) => ({ default: m.CourseStartsSoon })))
const AccessPaused = lazyPage(() => import('@/pages/student/AccessPaused'))
const PayBalance = lazyPage(() => import('@/pages/student/PayBalance').then((m) => ({ default: m.PayBalance })))

// Admin Dashboard Pages
const AdminDashboard = lazyPage(() => import('@/pages/admin/Dashboard').then((m) => ({ default: m.AdminDashboard })))
const InstructorDashboard = lazyPage(() => import('@/pages/instructor/Dashboard').then((m) => ({ default: m.InstructorDashboard })))
const CourseManagement = lazyPage(() => import('@/pages/admin/CourseManagement').then((m) => ({ default: m.CourseManagement })))
const CreateEditCourse = lazyPage(() => import('@/pages/admin/CreateEditCourse').then((m) => ({ default: m.CreateEditCourse })))
const CourseCurriculum = lazyPage(() => import('@/pages/admin/CourseCurriculum').then((m) => ({ default: m.CourseCurriculum })))
const StudentManagement = lazyPage(() => import('@/pages/admin/StudentManagement').then((m) => ({ default: m.StudentManagement })))
const PaymentManagement = lazyPage(() => import('@/pages/admin/PaymentManagement').then((m) => ({ default: m.PaymentManagement })))
const PlatformSettings = lazyPage(() => import('@/pages/admin/PlatformSettings').then((m) => ({ default: m.PlatformSettings })))
const PaymentGatewaySettings = lazyPage(() => import('@/pages/admin/PaymentGatewaySettings').then((m) => ({ default: m.PaymentGatewaySettings })))
const ScheduleManagement = lazyPage(() => import('@/pages/admin/ScheduleManagement').then((m) => ({ default: m.ScheduleManagement })))
const CertificateManagement = lazyPage(() => import('@/pages/admin/CertificateManagement').then((m) => ({ default: m.CertificateManagement })))
const UserManagement = lazyPage(() => import('@/pages/admin/UserManagement'))
const UserDetail = lazyPage(() => import('@/pages/admin/UserDetail'))
const EnrollmentManagement = lazyPage(() => import('@/pages/admin/EnrollmentManagement').then((m) => ({ default: m.EnrollmentManagement })))
const EnrollmentDetail = lazyPage(() => import('@/pages/admin/EnrollmentDetail').then((m) => ({ default: m.EnrollmentDetail })))
const PaymentDetail = lazyPage(() => import('@/pages/admin/PaymentDetail').then((m) => ({ default: m.PaymentDetail })))
const Cohorts = lazyPage(() => import('@/pages/admin/Cohorts').then((m) => ({ default: m.Cohorts })))
const Announcements = lazyPage(() => import('@/pages/admin/Announcements').then((m) => ({ default: m.Announcements })))
const AdminNotices = lazyPage(() => import('@/pages/admin/Notices').then((m) => ({ default: m.Notices })))
const AdminRestrictions = lazyPage(() => import('@/pages/admin/Restrictions').then((m) => ({ default: m.Restrictions })))
const AuditLog = lazyPage(() => import('@/pages/admin/AuditLog').then((m) => ({ default: m.AuditLog })))
const CohortDetail = lazyPage(() => import('@/pages/admin/CohortDetail').then((m) => ({ default: m.CohortDetail })))
const DiscountCodes = lazyPage(() => import('@/pages/admin/DiscountCodes').then((m) => ({ default: m.DiscountCodes })))
const DiscountCodeEditor = lazyPage(() => import('@/pages/admin/DiscountCodeEditor').then((m) => ({ default: m.DiscountCodeEditor })))
const InstallmentPlans = lazyPage(() => import('@/pages/admin/InstallmentPlans').then((m) => ({ default: m.InstallmentPlans })))
const InstallmentPlanEditor = lazyPage(() => import('@/pages/admin/InstallmentPlanEditor').then((m) => ({ default: m.InstallmentPlanEditor })))
const InstructorAssignments = lazyPage(() => import('@/pages/instructor/Assignments'))
const NewAssignment = lazyPage(() => import('@/pages/instructor/NewAssignment'))
const AssignmentSubmissions = lazyPage(() => import('@/pages/instructor/AssignmentSubmissions'))
const InstructorQuizzes = lazyPage(() => import('@/pages/instructor/Quizzes'))
const QuizAttempts = lazyPage(() => import('@/pages/instructor/QuizAttempts'))
const QuizAttemptMarking = lazyPage(() => import('@/pages/instructor/QuizAttemptMarking'))
const InstructorRoster = lazyPage(() => import('@/pages/instructor/Roster'))
const InstructorAnnouncements = lazyPage(() => import('@/pages/instructor/Announcements'))
const InstructorProfile = lazyPage(() => import('@/pages/instructor/Profile'))
const QuizEditor = lazyPage(() => import('@/pages/instructor/QuizEditor'))

// Error Pages
const NotFound = lazyPage(() => import('@/pages/errors/NotFound').then((m) => ({ default: m.NotFound })))

export const appRoutes = (
  <>
    {/* Public Routes */}
    <Route element={<PublicLayout />}>
      <Route path="/" element={<LandingPage />} />
      <Route path="/courses" element={<CourseCatalog />} />
      {/* Canonical slug-based route */}
      <Route path="/courses/:slug" element={<CourseDetails />} />
      {/* Legacy UUID route for redirect (handled by backend) */}
      <Route path="/courses/:id([0-9a-fA-F\-]{36})" element={<CourseDetails />} />
      <Route path="/about" element={<About />} />
      <Route path="/help-center" element={<HelpCenter />} />
      <Route path="/privacy-policy" element={<PrivacyPolicy />} />
      <Route path="/select-course" element={<SelectCourse />} />
      <Route path="/enrollment-success" element={<EnrollmentSuccess />} />
      <Route path="/activate-admin" element={<ActivateAdmin />} />
      <Route path="/404" element={<NotFound />} />
    </Route>

    {/* Sign-in screens: full-page form and art panel, without the site navigation. */}
    <Route path="/login" element={<Login />} />
    <Route path="/admin-login" element={<AdminLogin />} />
    <Route path="/instructor-login" element={<InstructorLogin />} />
    <Route path="/register" element={<Register />} />
    <Route path="/verify-email" element={<VerifyEmail />} />
    <Route path="/reset-password" element={<ResetPassword />} />

    {/* Student Dashboard Routes */}
    <Route
      element={
        <ProtectedRoute>
          <DashboardLayout />
        </ProtectedRoute>
      }
    >
      <Route path="/dashboard" element={<StudentDashboard />} />
      <Route path="/course-starts-soon/:courseId" element={<CourseStartsSoon />} />
      <Route path="/pay-balance/:courseId" element={<PayBalance />} />
      <Route path="/dashboard/access" element={<AccessPaused />} />
      <Route path="/dashboard/notices" element={<StudentNotices />} />
      <Route path="/dashboard/courses" element={<MyCourses />} />
      <Route path="/dashboard/courses/:id" element={<CourseDashboard />} />
      <Route path="/dashboard/courses/:id/lessons/:lessonId" element={<LessonView />} />
      <Route path="/dashboard/courses/:id/sessions" element={<LiveSession />} />
      <Route path="/dashboard/courses/:id/session/:sessionId" element={<LiveSession />} />
      <Route path="/dashboard/courses/:id/resources" element={<Resources />} />
      <Route path="/dashboard/certificates" element={<Certificates />} />
      <Route path="/dashboard/profile" element={<ProfileSettings />} />
      <Route path="/dashboard/assignments" element={<StudentAssignments />} />
      <Route path="/dashboard/results" element={<StudentResults />} />
      <Route path="/dashboard/assignments/:id" element={<AssignmentView />} />
      <Route path="/dashboard/payments" element={<StudentFees />} />
      <Route path="/dashboard/quizzes" element={<StudentQuizzes />} />
      <Route path="/dashboard/quizzes/:id" element={<StudentQuizDetails />} />
      <Route path="/dashboard/quiz-attempts/:id" element={<StudentQuizAttempt />} />
    </Route>

    {/* Admin Dashboard Routes */}
    <Route
      element={
        <AdminRoute>
          <AdminLayout />
        </AdminRoute>
      }
    >
      <Route path="/admin" element={<AdminDashboard />} />
      <Route path="/admin/courses" element={<CourseManagement />} />
      <Route path="/admin/courses/new" element={<CreateEditCourse />} />
      <Route path="/admin/courses/:id/edit" element={<CreateEditCourse />} />
      <Route path="/admin/courses/:id/curriculum" element={<CourseCurriculum />} />
      <Route path="/admin/cohorts" element={<Cohorts />} />
      <Route path="/admin/cohorts/:id" element={<CohortDetail />} />
      <Route path="/admin/students" element={<StudentManagement />} />
      <Route path="/admin/users" element={<UserManagement />} />
      <Route path="/admin/users/:id" element={<UserDetail />} />
      <Route path="/admin/payments" element={<PaymentManagement />} />
      <Route path="/admin/payments/:id" element={<PaymentDetail />} />
      <Route path="/admin/enrollments" element={<EnrollmentManagement />} />
      <Route path="/admin/enrollments/:id" element={<EnrollmentDetail />} />
      <Route path="/admin/discount-codes" element={<DiscountCodes />} />
      <Route path="/admin/discount-codes/:id" element={<DiscountCodeEditor />} />
      <Route path="/admin/installment-plans" element={<InstallmentPlans />} />
      <Route path="/admin/installment-plans/:id" element={<InstallmentPlanEditor />} />
      <Route path="/admin/payment-gateway" element={<PaymentGatewaySettings />} />
      <Route path="/admin/settings" element={<PlatformSettings />} />
      <Route path="/admin/announcements" element={<Announcements />} />
      <Route path="/admin/notices" element={<AdminNotices />} />
      <Route path="/admin/restrictions" element={<AdminRestrictions />} />
      <Route path="/admin/audit-logs" element={<AuditLog />} />
      <Route path="/admin/schedule" element={<ScheduleManagement />} />
      <Route path="/admin/certificates" element={<CertificateManagement />} />
    </Route>

    {/* Instructor dashboard routes */}
    <Route
      element={
        <ProtectedInstructorRoute>
          <InstructorLayout />
        </ProtectedInstructorRoute>
      }
    >
      <Route path="/instructor" element={<InstructorDashboard />} />
      <Route path="/instructor/courses" element={<CoursesList />} />
      <Route path="/instructor/courses/create" element={<CourseCreate />} />
      <Route path="/instructor/courses/:id/edit" element={<CourseEdit />} />
      <Route path="/instructor/courses/:id/curriculum" element={<CourseContent />} />
      <Route path="/instructor/assignments" element={<InstructorAssignments />} />
      <Route path="/instructor/assignments/new" element={<NewAssignment />} />
      <Route path="/instructor/assignments/:id/edit" element={<NewAssignment />} />
      <Route path="/instructor/assignments/:id" element={<AssignmentSubmissions />} />
      <Route path="/instructor/quizzes" element={<InstructorQuizzes />} />
      <Route path="/instructor/quizzes/:id" element={<QuizEditor />} />
      <Route path="/instructor/quizzes/:id/attempts" element={<QuizAttempts />} />
      <Route path="/instructor/quiz-attempts/:id" element={<QuizAttemptMarking />} />
      <Route path="/instructor/roster" element={<InstructorRoster />} />
      <Route path="/instructor/announcements" element={<InstructorAnnouncements />} />
      <Route path="/instructor/profile" element={<InstructorProfile />} />
    </Route>

    {/* Error Routes */}
    <Route path="*" element={<Navigate to="/404" replace />} />
  </>
)
