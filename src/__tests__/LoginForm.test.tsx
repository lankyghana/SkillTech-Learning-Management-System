import { render, screen, fireEvent } from '@testing-library/react';
import { Login as LoginForm } from '../pages/auth/Login';
import { MemoryRouter } from 'react-router-dom';

describe('LoginForm', () => {
  it('renders login form fields', () => {
    render(
      <MemoryRouter>
        <LoginForm />
      </MemoryRouter>
    );
    const emailInput = screen.getByLabelText('Email Address');
    const passwordInput = screen.getByLabelText('Password');
    expect(emailInput).toBeInTheDocument();
    expect(passwordInput).toBeInTheDocument();
    fireEvent.change(emailInput, { target: { value: 'test@example.com' } });
    fireEvent.change(passwordInput, { target: { value: 'password' } });
  });
});
