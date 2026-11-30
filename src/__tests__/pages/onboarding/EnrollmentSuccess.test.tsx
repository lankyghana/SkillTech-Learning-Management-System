import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, cleanup, screen } from '@testing-library/react';
import { lazy, Suspense } from 'react';
import { BrowserRouter, Routes, Route } from 'react-router-dom';
import { EnrollmentSuccess } from '@/pages/onboarding/EnrollmentSuccess';
import { useAuthStore } from '@/store/authStore';

const post = vi.hoisted(() => vi.fn());

vi.mock('@/lib/api', () => ({ api: { post, get: vi.fn() } }));

const wait = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

// Pages are lazy loaded in the app, so the confirmation page stays mounted while the next one loads.
const NextPage = lazy(async () => {
  await wait(50);
  return { default: () => <div>next page</div> };
});

const confirmPayment = async (returnTo: string | null) => {
  post.mockImplementation(async () => {
    await wait(10);
    return { data: { user: { id: 'u1', role: 'student' }, token: 'new-token' } };
  });
  if (returnTo) sessionStorage.setItem('balance_next', returnTo);
  useAuthStore.setState({ token: null, user: null, enrollmentIntentId: 'intent-1' });
  window.history.pushState({}, '', '/enrollment-success?reference=R1&state=S1');

  render(
    <BrowserRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Suspense fallback={<div>loading</div>}>
        <Routes>
          <Route path="/enrollment-success" element={<EnrollmentSuccess />} />
          <Route path="*" element={<NextPage />} />
        </Routes>
      </Suspense>
    </BrowserRouter>
  );

  await screen.findByText('next page');
  // Give a repeated verification time to happen before counting calls.
  await wait(100);
};

describe('EnrollmentSuccess', () => {
  afterEach(() => {
    cleanup();
    post.mockReset();
    localStorage.clear();
    sessionStorage.clear();
  });

  it('verifies the payment once', async () => {
    await confirmPayment(null);

    expect(post).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledWith('/payments/verify', {
      reference: 'R1',
      state: 'S1',
      enrollment_intent_id: 'intent-1',
    });
    expect(window.location.pathname).toBe('/dashboard');
  });

  it('returns to the page the student was paying a balance from', async () => {
    await confirmPayment('/courses/c1/learn');

    expect(post).toHaveBeenCalledTimes(1);
    expect(window.location.pathname).toBe('/courses/c1/learn');
  });
});
