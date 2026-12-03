import React, { useState } from 'react'
import apiClient from '@/services/apiClient'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import type { ManagedUser } from '@/hooks/useAdminUsers'

// Create or edit an account. Moved from the Users page so the account page can reuse it. One change: editing
// now starts from the account's saved bio, where it used to send an empty bio and wipe it.
interface UserFormModalProps {
  user: ManagedUser | null
  onClose: () => void
  /** Receives the API's explanation when an administrator invitation was involved. */
  onSave: (notice?: string) => void
}

export function UserFormModal({ user, onClose, onSave }: UserFormModalProps) {
  const [formData, setFormData] = useState({
    name: user?.name || '',
    email: user?.email || '',
    password: '',
    role: user?.role || 'student',
    full_name: user?.full_name || '',
    phone: user?.phone || '',
    bio: user?.bio || '',
  })
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  // A new administrator sets their own password from the emailed invitation.
  const invitingNewAdmin = !user && formData.role === 'admin'

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setLoading(true)
    setError('')

    try {
      const payload: Record<string, unknown> = { ...formData }
      
      // Remove password if not set (for updates), or not used (new administrators)
      if (invitingNewAdmin || (user && !payload.password)) {
        delete payload.password
      }

      const { data } = user
        ? await apiClient.put(`/api/users/${user.id}`, payload)
        : await apiClient.post('/api/users', payload)

      onSave(data?.code === 'ADMIN_ACTIVATION_REQUIRED' ? data.message : undefined)
      onClose()
    } catch (err) {
      const data = (err as { response?: { data?: { message?: string; code?: string } } })?.response?.data

      // The account was saved but the email failed: show the list, so it is not created twice.
      if (data?.code === 'INVITATION_NOT_SENT') {
        onSave(data.message)
        onClose()
        return
      }

      setError(data?.message || 'Failed to save user')
    } finally {
      setLoading(false)
    }
  }

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
      <Card className="w-full max-w-2xl max-h-[90vh] overflow-y-auto">
        <div className="p-6">
          <h2 className="text-2xl font-bold mb-4">
            {user ? 'Edit User' : 'Create New User'}
          </h2>

          {error && (
            <div className="bg-red-50 text-red-600 p-3 rounded mb-4">
              {error}
            </div>
          )}

          <form onSubmit={handleSubmit} className="space-y-4">
            <div className="grid grid-cols-2 gap-4">
              <Input
                label="Name *"
                value={formData.name}
                onChange={(e) => setFormData({ ...formData, name: e.target.value })}
                required
              />

              <Input
                label="Email *"
                type="email"
                value={formData.email}
                onChange={(e) => setFormData({ ...formData, email: e.target.value })}
                required
              />
            </div>

            <div className="grid grid-cols-2 gap-4">
              <Input
                label={user ? 'Password (leave blank to keep current)' : invitingNewAdmin ? 'Password' : 'Password *'}
                type="password"
                value={invitingNewAdmin ? '' : formData.password}
                onChange={(e) => setFormData({ ...formData, password: e.target.value })}
                required={!user && !invitingNewAdmin}
                disabled={invitingNewAdmin}
              />

              <div>
                <label htmlFor="user-role" className="block text-sm font-medium mb-1">Role *</label>
                <select
                  id="user-role"
                  name="role"
                  className="w-full p-2 border rounded"
                  value={formData.role}
                  onChange={(e) => setFormData({ ...formData, role: e.target.value as 'admin' | 'instructor' | 'student' })}
                  required
                >
                  <option value="student">Student</option>
                  <option value="instructor">Instructor</option>
                  <option value="admin">Admin</option>
                </select>
              </div>
            </div>

            {formData.role === 'admin' && user?.role !== 'admin' && (
              <p className="text-sm text-text-light">
                An activation link is emailed to this address. The account becomes an administrator only after the
                owner uses it to set a new password.
              </p>
            )}

            <Input
              label="Full Name"
              value={formData.full_name}
              onChange={(e) => setFormData({ ...formData, full_name: e.target.value })}
            />

            <Input
              label="Phone"
              value={formData.phone}
              onChange={(e) => setFormData({ ...formData, phone: e.target.value })}
            />

            <div>
              <label htmlFor="user-bio" className="block text-sm font-medium mb-1">Bio</label>
              <textarea
                id="user-bio"
                name="bio"
                className="w-full p-2 border rounded"
                rows={3}
                value={formData.bio}
                onChange={(e) => setFormData({ ...formData, bio: e.target.value })}
              />
            </div>

            <div className="flex gap-3 justify-end">
              <Button type="button" variant="ghost" onClick={onClose}>
                Cancel
              </Button>
              <Button type="submit" isLoading={loading}>
                {user ? 'Update' : 'Create'} User
              </Button>
            </div>
          </form>
        </div>
      </Card>
    </div>
  )
}
