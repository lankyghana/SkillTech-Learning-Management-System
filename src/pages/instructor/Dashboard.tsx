import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { Link } from 'react-router-dom'

export const InstructorDashboard = () => {
  return (
    <div>
      <div className="flex items-center justify-between mb-6">
        <h1 className="text-3xl font-semibold">Instructor Dashboard</h1>
        <div className="flex items-center gap-3 flex-wrap">
          <Link to="/instructor/courses"><Button variant="ghost">Manage Courses</Button></Link>
          <Link to="/instructor/courses/create"><Button>Create Course</Button></Link>
          <Link to="/instructor/assignments"><Button variant="ghost">Assignments</Button></Link>
          <Link to="/instructor/assignments/new"><Button>Create Assignment</Button></Link>
        </div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <Card className="p-6 col-span-2">
          <h2 className="text-lg font-semibold mb-3">Your courses</h2>
          <p className="text-gray-500">Open your courses to review cohorts and their progress.</p>
          <div className="mt-4">
            <Link to="/instructor/courses"><Button variant="ghost">View my courses</Button></Link>
          </div>
        </Card>

        <Card className="p-6">
          <h2 className="text-lg font-semibold mb-3">Assignments workspace</h2>
          <p className="text-gray-500 text-sm mb-4">
            Create homework, share instructions, review submissions, and grade learners from a single view.
          </p>
          <div className="flex gap-3">
            <Link to="/instructor/assignments"><Button variant="ghost">Manage assignments</Button></Link>
          </div>
        </Card>
      </div>
    </div>
  )
}

export default InstructorDashboard
