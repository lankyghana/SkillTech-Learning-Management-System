// The checks the dashboard has already loaded, so the header bell does not ask for them again.
import { create } from 'zustand'
import type { ReadyAlerts } from '@/hooks/useAdminAlerts'

export const useAdminAlertsStore = create<{ fromDashboard: ReadyAlerts | null }>(() => ({ fromDashboard: null }))
