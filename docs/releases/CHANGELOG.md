\# Release Notes — v1.0.0 (Baseline Production Release)



\*\*Release Date:\*\* 2026-11-18 (Application code freeze: 2026-07-20)  

\*\*Git Tag / Commit:\*\* `v1.0.0` (`19bd7d3`)  

\*\*Release Owner (CM-08):\*\* Member 2  

\*\*Documentation Owner (DOC-07):\*\* Member 8  



\## Target Audience

\* \*\*Students \& Instructors:\*\* Baseline cohort enrollment, course access, assignments, quizzes, and certificate generation.

\* \*\*Administrators:\*\* Core platform administration, payment/balance tracking, and session management.

\* \*\*Developers \& Stakeholders:\*\* Establishes the formal release baseline from the pre-modernization codebase prior to the 9-member SRS expansion rollout.



\---



\## Summary

Version `v1.0.0` marks the formal baseline release of the SkillTech Cohort Enrollment \& Learning Management Platform (`19bd7d3`), consolidating initial platform build-out, core functional expansion (payments, balances, certificates, admin tools), and subsequent deployment, webhook, and performance refinements.



\## What's New (Core Baseline Capabilities)

\* \*\*Authentication \& Role Routing (`SYS-01`, `SYS-03`):\*\* Shared login/logout flows and basic portal routing.

\* \*\*Student Course \& Assessment Access (`STU-01`, `STU-03`–`STU-09`):\*\* Baseline student dashboard, course details/materials, lesson progress, assignment submissions, quiz participation, and grade viewing.

\* \*\*Payment Processing \& Balances (`STU-11`, `PAY-06`, `PAY-07`):\*\* Payment gateway integration, webhook handling (`5822bb0`), student balance tracking, and configurable enrollment-fee settings (`1674d35`).

\* \*\*Certificates \& Admin Controls (`ADM-01`, `ADM-11`, `ADM-12`):\*\* Automated certificate generation, session management, admin date overrides (`7fe4b79`), and baseline administrative management tools.

\* \*\*URL \& Hosting Support (`SYS-04`, `SYS-12`):\*\* Slug-based course URLs, header/CORS configurations, and SPA hosting support.



\## Improvements \& Fixes

\* \*\*Deployment \& Performance:\*\* Added deployment configuration refinements and performance optimizations implemented between June and July 2026.

\* \*\*Regression \& Defect Fixes:\*\* Resolved header issues, small API updates, and the `App.tsx` rendering regression prior to freeze.



\## Deferred Items \& Known Limitations

\* \*\*Full Three-Portal SRS Expansion (Deferred to post-`v1.0.0` releases):\*\* Dedicated Instructor Portal workflows (`INS-01`–`INS-16`), granular Admin installment/grace-period automation (`ADM-16`–`ADM-21`, `PAY-01`–`PAY-11`), and student course-listing visibility fixes (`STU-02`) are scheduled for upcoming releases tracked under `#107` and `#85`.

\* \*\*Automated Test Coverage:\*\* CI (`ci.yml`) currently validates linting, TypeScript compilation (`tsc --noEmit`), and production builds, but does not execute automated PHP/frontend test suites against post-V4 changes.

\* \*\*Documentation \& Technical Debt:\*\* Legacy/stale artifacts (e.g., root `CourseController.php`, duplicate migrations, committed build outputs, and double CORS middleware) remain slated for cleanup under `QD-04` / `QD-07`.



\## Verification \& Upgrade Notes

\* \*\*Acceptance Status:\*\* Baseline snapshot documented prior to formal SRS acceptance testing (`#85`).

\* \*\*Deployment Notes:\*\* Ensure payment webhook endpoints and enrollment-fee environment settings are configured before enabling live cohort registrations.

