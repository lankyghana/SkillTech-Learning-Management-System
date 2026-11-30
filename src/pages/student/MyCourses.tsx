import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import { useAuthStore } from '@/store/authStore'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'


type CourseSummary = {
  id: string
  title: string
  short_description?: string | null
  enrollment_id: string
  progress_percentage?: number
}

const LOAD_ERROR = 'We couldn’t load your courses. Please try again.'

export const MyCourses = () => {
  const { user } = useAuthStore()
  const [courses, setCourses] = useState<CourseSummary[]>([])
  // Starts true: until the first request finishes we do not know whether the student has courses.
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const fetchMyCourses = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const response = await apiClient.get<CourseSummary[]>('/api/student/courses')
      setCourses(response.data)
    } catch (err) {
      // A failed request is not the same as having no courses (#52): say so, and offer a retry.
      setCourses([])
      setError(apiErrorMessage(err, LOAD_ERROR))
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    if (!user) return
    fetchMyCourses()
  }, [user, fetchMyCourses])

  return (
    <div>
      <h1 className="text-3xl font-heading font-bold mb-6">My Courses</h1>
      {loading && <p>Loading...</p>}

      {!loading && error && (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
          <p className="font-semibold">We couldn’t load your courses.</p>
          {error !== LOAD_ERROR && <p className="mt-1">{error}</p>}
          <Button type="button" variant="outline" className="mt-3" onClick={fetchMyCourses}>
            Try again
          </Button>
        </div>
      )}

      {!loading && !error && courses.length === 0 && (
        <p className="text-text-light">You are not enrolled in any courses yet.</p>
      )}

      <div className="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
        {courses.map((c) => (
          <Card key={c.enrollment_id}>
            <h3 className="text-lg font-semibold">{c.title}</h3>
            {c.short_description && <p className="text-text-light text-sm">{c.short_description}</p>}
            <div className="mt-3 flex items-center justify-between">
              <div className="text-sm text-text-light">Progress: {c.progress_percentage ?? 0}%</div>
              <Button asChild>
                <Link to={`/dashboard/courses/${c.id}`}>Open</Link>
              </Button>
            </div>
          </Card>
        ))}
      </div>
    </div>
  )
}
