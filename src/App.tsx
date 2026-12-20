import { BrowserRouter as Router, Routes } from 'react-router-dom'
import { Suspense } from 'react'
import ErrorBoundary from '@/components/ErrorBoundary'
import { appRoutes } from '@/routes'
import { cn } from '@/lib/utils'

function PageLoader() {
  return (
    <div className={cn("min-h-screen flex items-center justify-center")}>
      <div className={cn("animate-spin rounded-full h-12 w-12 border-b-2 border-primary")}></div>
    </div>
  )
}

function App() {
  // The app does not wait for "who is signed in" before it draws. Every guarded route (ProtectedRoute,
  // AdminRoute, InstructorRoute) already shows its own loading state until the answer arrives, so the
  // page's code downloads while /api/user is still on its way, instead of after it. Public pages draw at
  // once. Waiting here put a blank screen and one full round trip in front of every page for a signed-in visitor.
  return (
    // Transitions stay off (React Router 7 turns them on unless told not to): with them, a click on a page whose
    // code is not loaded yet leaves the old page on screen until the code arrives, which reads as "nothing
    // happened". Without them the portal shows its skeleton at once (see RouteFallback).
    <Router useTransitions={false}>
      <ErrorBoundary>
        <Suspense fallback={<PageLoader />}>
          <Routes>{appRoutes}</Routes>
        </Suspense>
      </ErrorBoundary>
    </Router>
  )
}

export default App
