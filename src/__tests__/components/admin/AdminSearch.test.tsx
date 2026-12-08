import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { AdminSearch } from '@/components/admin/AdminSearch'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const Address = () => {
  const { pathname, search } = useLocation()
  return <p data-testid="address">{pathname + search}</p>
}

const renderSearch = () => {
  render(
    <MemoryRouter initialEntries={['/admin']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <AdminSearch />
      <Address />
    </MemoryRouter>
  )
  return screen.getByRole('combobox', { name: 'Search users' })
}

const student = { id: 4, name: 'Kofi', full_name: 'Kofi Test', email: 'kofi@example.com', role: 'student' }

/** The first matches, and how many there are altogether. */
const found = (users: unknown[], total = users.length) => ({ data: { data: users, total } })

describe('AdminSearch', () => {
  // Braces matter: a function returned from beforeEach is run as a cleanup step.
  beforeEach(() => {
    get.mockReset()
  })

  it.each([
    ['Control', '{Control>}k{/Control}'],
    ['Command', '{Meta>}k{/Meta}'],
  ])('is focused by %s K', async (_key, keys) => {
    const box = renderSearch()

    await userEvent.keyboard(keys)

    expect(box).toHaveFocus()
  })

  it('does not search for a single character', async () => {
    const box = renderSearch()

    await userEvent.type(box, 'k')
    await new Promise((resolve) => setTimeout(resolve, 400))

    expect(get).not.toHaveBeenCalled()
  })

  it('searches once typing pauses and opens the chosen user', async () => {
    get.mockResolvedValue(found([student]) as never)
    const box = renderSearch()

    await userEvent.type(box, 'kofi')
    await userEvent.click(await screen.findByRole('option', { name: /Kofi Test/ }))

    expect(get).toHaveBeenCalledTimes(1)
    expect(get).toHaveBeenCalledWith('/api/admin/users', expect.objectContaining({ params: { search: 'kofi', per_page: 6 } }))
    await waitFor(() => expect(screen.getByTestId('address')).toHaveTextContent('/admin/users?search=kofi%40example.com'))
  })

  it('chooses a result with the arrow keys', async () => {
    get.mockResolvedValue(found([student]) as never)
    const box = renderSearch()

    await userEvent.type(box, 'kofi')
    await screen.findByRole('option')
    await userEvent.keyboard('{ArrowDown}{Enter}')

    await waitFor(() => expect(screen.getByTestId('address')).toHaveTextContent('search=kofi%40example.com'))
  })

  it('sends the typed words to the Users page on Enter', async () => {
    get.mockResolvedValue(found([student]) as never)
    const box = renderSearch()

    await userEvent.type(box, 'kofi{Enter}')

    await waitFor(() => expect(screen.getByTestId('address')).toHaveTextContent('/admin/users?search=kofi'))
  })

  it('says how many more there are than it shows', async () => {
    get.mockResolvedValue(found([student], 40) as never)
    const box = renderSearch()

    await userEvent.type(box, 'ko')

    expect(await screen.findByText('39 more. Press Enter to see all in Users.')).toBeInTheDocument()
  })

  it('says when nobody matches', async () => {
    get.mockResolvedValue(found([]) as never)
    const box = renderSearch()

    await userEvent.type(box, 'zz')

    expect(await screen.findByText('No users match.')).toBeInTheDocument()
  })

  it('reports a failed search instead of an empty result', async () => {
    get.mockRejectedValue(new Error('offline'))
    const box = renderSearch()

    await userEvent.type(box, 'zz')

    expect(await screen.findByText('Search failed. Try again.')).toBeInTheDocument()
    expect(screen.queryByText('No users match.')).not.toBeInTheDocument()
  })
})
