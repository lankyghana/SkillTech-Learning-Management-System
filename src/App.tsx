import { BrowserRouter as Router, Routes, Route, Navigate } from 'react-router-dom'
import { lazy, Suspense } from 'react'
import { useAuthStore } from '@/store/authStore'
import { PublicLayout } from '@/components/layouts/PublicLayout'
import { DashboardLayout } from '@/components/layouts/DashboardLayout'
import { AdminLayout } from '@/components/layouts/AdminLayout'
import { InstructorLayout } from '@/components/layouts/InstructorLayout'
import { ProtectedInstructorRoute } from '@/components/auth/ProtectedInstructorRoute'
import { ProtectedRoute } from '@/components/auth/ProtectedRoute'
import { AdminRoute } from '@/components/auth/AdminRoute'
import ErrorBoundary from '@/components/ErrorBoundary'
import { cn } from '@/lib/utils'

// Instructor course-management pages
const CoursesList = lazy(() => import('@/pages/instructor/CoursesList'))
const CourseCreate = lazy(() => import('@/pages/instructor/CourseCreate'))
const CourseEdit = lazy(() => import('@/pages/instructor/CourseEdit'))
const CourseContent = lazy(() => import('@/pages/instructor/CourseContent'))

// Public Pages
const LandingPage = lazy(() => import('@/pages/public/LandingPage').then((m) => ({ default: m.LandingPage })))
const CourseCatalog = lazy(() => import('@/pages/public/CourseCatalog').then((m) => ({ default: m.CourseCatalog })))
const CourseDetails = lazy(() => import('@/pages/public/CourseDetails').then((m) => ({ default: m.CourseDetails })))
const Login = lazy(() => import('@/pages/auth/Login').then((m) => ({ default: m.Login })))
const Register = lazy(() => import('@/pages/auth/Register').then((m) => ({ default: m.Register })))
const AdminLogin = lazy(() => import('@/pages/auth/AdminLogin').then((m) => ({ default: m.AdminLogin })))
const InstructorLogin = lazy(() => import('@/pages/auth/InstructorLogin').then((m) => ({ default: m.InstructorLogin })))
const VerifyEmail = lazy(() => import('@/pages/auth/VerifyEmail').then((m) => ({ default: m.VerifyEmail })))
const ResetPassword = lazy(() => import('@/pages/auth/ResetPassword').then((m) => ({ default: m.ResetPassword })))
const ActivateAdmin = lazy(() => import('@/pages/auth/ActivateAdmin').then((m) => ({ default: m.ActivateAdmin })))
const PrivacyPolicy = lazy(() => import('@/pages/public/PrivacyPolicy').then((m) => ({ default: m.PrivacyPolicy })))
const About = lazy(() => import('@/pages/public/About').then((m) => ({ default: m.About })))
const HelpCenter = lazy(() => import('@/pages/public/HelpCenter').then((m) => ({ default: m.HelpCenter })))

// Onboarding Pages
const SelectCourse = lazy(() => import('@/pages/onboarding/SelectCourse').then((m) => ({ default: m.SelectCourse })))
const EnrollmentSuccess = lazy(() => import('@/pages/onboarding/EnrollmentSuccess').then((m) => ({ default: m.EnrollmentSuccess })))

// Student Dashboard Pages
const StudentDashboard = lazy(() => import('@/pages/student/Dashboard').then((m) => ({ default: m.StudentDashboard })))
const MyCourses = lazy(() => import('@/pages/student/MyCourses').then((m) => ({ default: m.MyCourses })))
const CourseDashboard = lazy(() => import('@/pages/student/CourseDashboard').then((m) => ({ default: m.CourseDashboard })))
const LiveSession = lazy(() => import('@/pages/student/LiveSession').then((m) => ({ default: m.LiveSession })))
const Resources = lazy(() => import('@/pages/student/Resources').then((m) => ({ default: m.Resources })))
const Certificates = lazy(() => import('@/pages/student/Certificates').then((m) => ({ default: m.Certificates })))
const ProfileSettings = lazy(() => import('@/pages/student/ProfileSettings').then((m) => ({ default: m.ProfileSettings })))
const StudentAssignments = lazy(() => import('@/pages/student/Assignments'))
const StudentFees = lazy(() => import('@/pages/student/Fees'))
const StudentQuizzes = lazy(() => import('@/pages/student/Quizzes'))
const StudentQuizDetails = lazy(() => import('@/pages/student/QuizDetails'))
const StudentQuizAttempt = lazy(() => import('@/pages/student/QuizAttempt'))
const StudentResults = lazy(() => import('@/pages/student/Results'))
const StudentNotices = lazy(() => import('@/pages/student/Notices'))
const AssignmentView = lazy(() => import('@/pages/student/AssignmentView'))
const CourseStartsSoon = lazy(() => import('@/pages/student/CourseStartsSoon').then((m) => ({ default: m.CourseStartsSoon })))
const AccessPaused = lazy(() => import('@/pages/student/AccessPaused'))
const PayBalance = lazy(() => import('@/pages/student/PayBalance').then((m) => ({ default: m.PayBalance })))

// Admin Dashboard Pages
const AdminDashboard = lazy(() => import('@/pages/admin/Dashboard').then((m) => ({ default: m.AdminDashboard })))
const InstructorDashboard = lazy(() => import('@/pages/instructor/Dashboard').then((m) => ({ default: m.InstructorDashboard })))
const CourseManagement = lazy(() => import('@/pages/admin/CourseManagement').then((m) => ({ default: m.CourseManagement })))
const CreateEditCourse = lazy(() => import('@/pages/admin/CreateEditCourse').then((m) => ({ default: m.CreateEditCourse })))
const CourseCurriculum = lazy(() => import('@/pages/admin/CourseCurriculum').then((m) => ({ default: m.CourseCurriculum })))
const StudentManagement = lazy(() => import('@/pages/admin/StudentManagement').then((m) => ({ default: m.StudentManagement })))
const PaymentManagement = lazy(() => import('@/pages/admin/PaymentManagement').then((m) => ({ default: m.PaymentManagement })))
const PlatformSettings = lazy(() => import('@/pages/admin/PlatformSettings').then((m) => ({ default: m.PlatformSettings })))
const PaymentGatewaySettings = lazy(() => import('@/pages/admin/PaymentGatewaySettings').then((m) => ({ default: m.PaymentGatewaySettings })))
const ScheduleManagement = lazy(() => import('@/pages/admin/ScheduleManagement').then((m) => ({ default: m.ScheduleManagement })))
const CertificateManagement = lazy(() => import('@/pages/admin/CertificateManagement').then((m) => ({ default: m.CertificateManagement })))
const UserManagement = lazy(() => import('@/pages/admin/UserManagement'))
const UserDetail = lazy(() => import('@/pages/admin/UserDetail'))
const EnrollmentManagement = lazy(() => import('@/pages/admin/EnrollmentManagement').then((m) => ({ default: m.EnrollmentManagement })))
const EnrollmentDetail = lazy(() => import('@/pages/admin/EnrollmentDetail').then((m) => ({ default: m.EnrollmentDetail })))
const PaymentDetail = lazy(() => import('@/pages/admin/PaymentDetail').then((m) => ({ default: m.PaymentDetail })))
const Cohorts = lazy(() => import('@/pages/admin/Cohorts').then((m) => ({ default: m.Cohorts })))
const Announcements = lazy(() => import('@/pages/admin/Announcements').then((m) => ({ default: m.Announcements })))
const AdminNotices = lazy(() => import('@/pages/admin/Notices').then((m) => ({ default: m.Notices })))
const AdminRestrictions = lazy(() => import('@/pages/admin/Restrictions').then((m) => ({ default: m.Restrictions })))
const AuditLog = lazy(() => import('@/pages/admin/AuditLog').then((m) => ({ default: m.AuditLog })))
const CohortDetail = lazy(() => import('@/pages/admin/CohortDetail').then((m) => ({ default: m.CohortDetail })))
const DiscountCodes = lazy(() => import('@/pages/admin/DiscountCodes').then((m) => ({ default: m.DiscountCodes })))
const DiscountCodeEditor = lazy(() => import('@/pages/admin/DiscountCodeEditor').then((m) => ({ default: m.DiscountCodeEditor })))
const InstallmentPlans = lazy(() => import('@/pages/admin/InstallmentPlans').then((m) => ({ default: m.InstallmentPlans })))
const InstallmentPlanEditor = lazy(() => import('@/pages/admin/InstallmentPlanEditor').then((m) => ({ default: m.InstallmentPlanEditor })))
const InstructorAssignments = lazy(() => import('@/pages/instructor/Assignments'))
const NewAssignment = lazy(() => import('@/pages/instructor/NewAssignment'))
const AssignmentSubmissions = lazy(() => import('@/pages/instructor/AssignmentSubmissions'))
const InstructorQuizzes = lazy(() => import('@/pages/instructor/Quizzes'))
const QuizAttempts = lazy(() => import('@/pages/instructor/QuizAttempts'))
const QuizAttemptMarking = lazy(() => import('@/pages/instructor/QuizAttemptMarking'))
const InstructorRoster = lazy(() => import('@/pages/instructor/Roster'))
const InstructorAnnouncements = lazy(() => import('@/pages/instructor/Announcements'))
const InstructorProfile = lazy(() => import('@/pages/instructor/Profile'))
const QuizEditor = lazy(() => import('@/pages/instructor/QuizEditor'))

// Error Pages
const NotFound = lazy(() => import('@/pages/errors/NotFound').then((m) => ({ default: m.NotFound })))

function PageLoader() {
  return (
    <div className={cn("min-h-screen flex items-center justify-center")}>
      <div className={cn("animate-spin rounded-full h-12 w-12 border-b-2 border-primary")}></div>
    </div>
  )
}

function App() {
  // `user` is intentionally not referenced in this file. Keep `loading`.
  const { loading } = useAuthStore()

  if (loading) {
    return <PageLoader />
  }

  return (
    <Router future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <ErrorBoundary>
        <Suspense fallback={<PageLoader />}>
          <Routes>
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
          </Routes>
        </Suspense>
      </ErrorBoundary>
    </Router>
  )
}

export default App
