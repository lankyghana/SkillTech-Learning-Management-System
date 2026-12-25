# Cohort Enrollment Platform

A polished, open-source platform for running cohort-based online courses. This repository implements a full-stack learning platform using React + TypeScript on the frontend and Laravel for backend services, authentication, and storage.

---

## Overview

The Cohort Enrollment Platform provides course discovery, enrollment, payment handling, live session scheduling, resource distribution, and completion certificates. It supports three main roles: students, instructors, and administrators.

Key goals:
- Fast developer experience with Vite + TypeScript
- Safe, typed access to the Laravel API
- Simple payment integration via Paystack
- Extensible components and APIs for custom features

---

## Features

- Course catalog and search
- Instructor-managed course creation and curriculum builder
- Live session scheduling and notifications
- Student enrollment, progress tracking, and certificates
- Payments via Paystack with server-side verification
- Admin dashboards: user, payments, sessions, analytics
- API surface via Laravel

---

## Tech stack

- Frontend: React, TypeScript, Vite, Tailwind CSS
- Backend: Laravel (API), MySQL/PostgreSQL
- Payments: Paystack (client-side widget + server verification)
- State: Zustand; Forms: React Hook Form
- Tests / Tooling: Vitest, ESLint, Prettier

---

## Quickstart (local)

Prerequisites:
- Node.js 18+ and npm
- A Laravel backend project (see `backend` directory)
- Optional: Paystack account (payments)

1. Clone the repo

```bash
git clone https://github.com/lankyghana/SkillTech-Learning-Management-System.git
cd SkillTech-Learning-Management-System
```

This is a monorepo: the React frontend lives at the repository root and the Laravel API lives in `backend/`. See [`README_MONOREPO.md`](README_MONOREPO.md) for the layout and how the two fit together.

2. Install dependencies

```bash
npm install
```

3. Configure the environment. All settings, including the frontend's optional `VITE_*` values, live in `backend/.env`: Vite reads its environment from `backend/` (`envDir` in `vite.config.ts`), not from the repository root. No frontend variable is needed for local development. See `docs/ENVIRONMENTS.md` for every variable and its value per environment.

4. Set up the backend and initialize the database by running the Laravel migrations. See [`backend/README.md`](backend/README.md) for instructions, then start the API with `php artisan serve` from `backend/`.

5. Start dev server

```bash
npm run dev
```

Open http://localhost:5173

---

## Usage guide

- Sign up (or provision a test user) via the application.
- As an instructor, create courses, add modules and lessons, then publish.
- Students browse and enroll in published courses.
- Instructors schedule sessions via the session UI — notifications are sent to enrolled students.
- Payments are initiated and verified server-side (the browser never needs gateway keys).

---

## Roles and functionality

- Student:
	- Browse catalog, enroll in courses
	- Access course materials and live sessions
	- Track progress and download certificates

- Instructor:
	- Create and edit courses, modules, lessons
	- Schedule live sessions and notify students
	- Manage enrolled students and view analytics

- Admin:
	- Full access: user management, payments, site analytics
	- Run final-save operations and enforce platform policies

---

## Session creation & notifications

- Sessions are stored in `course_sessions`.
- Creating a session inserts a row and (optionally) creates notifications for students in the corresponding `enrollments` rows.
- The client uses the Create Session modal (`src/components/sessions/CreateSessionModal.tsx`) and the service helpers in `src/services/sessions.ts`.

---

## Payment workflow (Paystack)

1. Client requests a checkout URL from the backend via `/api/payments/initiate`.
2. Backend initializes the gateway server-side and returns `payment_url` / `authorization_url`.
3. After payment, the client calls `/api/payments/verify` with the transaction reference.
4. Backend verifies the transaction, writes `payments` / `enrollments`, and returns success.

---

## Folder structure (high level)

```
.
├── backend/                # Laravel backend application
├── src/
│   ├── components/         # UI components, modals, page fragments
│   ├── pages/              # Route-level pages
│   ├── services/           # API client and service modules
│   ├── hooks/              # Reusable hooks
│   ├── types/              # Shared TypeScript types
│   └── main.tsx            # App entry
├── scripts/                # Developer scripts and checks
├── docs/                   # Supporting documentation
├── package.json
└── README.md
```

---

## Contributing

See `CONTRIBUTING.md` for development workflow, code style, commit conventions, and how to open issues and pull requests.

---

## License

This project is released under the MIT License — see `LICENSE` for details.

---

## Support

If you find a bug or want to request a feature, please open an issue using the templates in the repository. For urgent questions, contact the maintainer listed in the repository.

---

© 2025 lankyghana

