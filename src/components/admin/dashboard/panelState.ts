/** One panel's part of the dashboard response. */
export type PanelState<T> = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; data: T }
