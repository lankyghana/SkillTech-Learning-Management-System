# Payment & Paystack Setup

This document explains how to set up Paystack with the Laravel backend and how the enrollment flow works.

## Overview

- Client requests a checkout URL from the backend via `/api/payments/initiate`.
- Backend initializes Paystack server-side and returns `payment_url` / `authorization_url`.
- After a successful payment, the client sends the transaction reference to `POST /api/payments/verify`.
- The Laravel backend verifies the transaction with Paystack (server-side), creates an `enrollments` record, updates the payment status, and can send a confirmation email using Laravel's built-in mail capabilities.

## Required Environment Variables

### Backend (`backend/.env`)

- `PAYSTACK_SECRET_KEY` - Your Paystack secret key for server-side verification.
- `PAYSTACK_PUBLIC_KEY` - Your Paystack public key.
- `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` - Configuration for sending emails via Laravel Mail.

### Frontend (`.env`)

- `VITE_API_BASE_URL` - The base URL for your Laravel backend (e.g., `http://localhost:8000`).

## API Endpoint for Verification

`POST /api/payments/verify` with `{ "reference": "...", "state": "..." }`. The course and amount are taken from the stored payment, never from the request. Paystack also notifies `POST /api/webhooks/paystack`; register that address in the Paystack dashboard. Authentication, responses, errors and what happens when the amount or currency does not match are described in [API.md](./API.md#payment-verification-45).

## When the amount or currency differs

A short payment or another currency is not confirmed and nothing is credited. An overpayment is confirmed for the expected amount only: the difference is not credited, allocated or refunded automatically. Every case is flagged for an administrator and listed in payment reconciliation. Any refund is made by hand in the Paystack dashboard.

## Security Notes

- Never expose your `PAYSTACK_SECRET_KEY` in frontend code. It must only be used on the server.
- Use Laravel's policies and authorization to protect the verification endpoint and other sensitive routes.

## Troubleshooting

- If verification fails, check the Laravel application logs (`storage/logs/laravel.log`).
- Inspect the network response from the `/api/payments/verify` endpoint in your browser's developer tools.
- Check the Paystack dashboard for transaction details and potential errors.

## Testing Notes

- Use Paystack's test mode with test card details to simulate payments.
- Ensure your `.env` file in the `backend` directory contains your Paystack test keys.
- You can manually call the verification endpoint using an API client like Postman or Insomnia to test the backend logic independently of the frontend.


