# Feature Test Results

Dec 16, 2026 ·

## Summary

Initially tested on 7th December and then retested on 13 December and 16th December on the latest code (the new ZIP), whose home page matches the redesigned live site. Most features work: signing in with the right password, each role staying in its own area, assigning instructors, uploading materials, the lesson editor, and pausing and reopening a student's access.

Three problems were noticed actually.

1. **Email and phone number are never verified.** Found in the code and not yet tried on the live site: sign-in never checks that the email is confirmed, and phone numbers are not checked at all. Anyone can sign up with an address or number that is not theirs and reach the student sign-up flow, where they could probe the site. A threat actor could gain unauthorized access and map out our website

2. **Assignments never reach students.** An instructor can create one, but cannot choose a course or publish it, so it stays a draft.

3. **The wrong-password message disappears almost at once.** When you try to log in and type a wrong message the "invalid credentials" message flashes, then the page reloads and clears it and the boxes, so the person may miss it (student, instructor and admin).

## Public pages on the live website

First checked on 7 December and rechecked on 13 December and 16 December on skilltechcohort.com, by looking only; nothing was submitted. The site was redesigned in between, so the table shows the 13 December result. The recheck was on a computer-sized window; phone and tablet widths could not be rechecked.

| Feature                                 | Result        | Note                                                                                                                                                                                                         |
|-----------------------------------------|---------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Home page                               | Works         | New design. The "Let\`s think Digital.." typo is gone. After the spinner, the headline appears.                                                                                                              |
| Course list and course details          | Works         | Web Development, Virtual Assistant, Backend Development, Python Programming and UI/UX Design are listed; the Web Development page opens.                                                                     |
| About page                              | Works         |                                                                                                                                                                                                              |
| Help Center                             | Works         | Redesigned; no broken symbols found.                                                                                                                                                                         |
| Privacy Policy                          | Works         | Redesigned; no broken symbols and the [ ] around the dates are gone.                                                                                                                                       |
| Sign-up page                            | Works         | Loads correctly; the form was not submitted.                                                                                                                                                                 |
| Phone menu and phone and tablet layouts | Not rechecked | The 7 December check passed on the old design only.                                                                                                                                                          |
| Paused-access page (/dashboard/access)  | Not confirmed | On 7 December it showed "Page not found". The browser used on 13 December was signed in as an instructor and was sent to the instructor area, so this page could not be tested. A student account is needed. |

## Student, instructor and admin features

Checked on 13 December on a private copy of the latest code with made-up accounts, at phone, tablet and computer widths. Issue numbers show the closest finished feature.

| Feature                                                                       | Issue       | Result                | Note                                                                                               |
|-------------------------------------------------------------------------------|-------------|-----------------------|----------------------------------------------------------------------------------------------------|
| Each role is kept out of the others' areas                                    | #4, #5    | Works                 |                                                                                                    |
| Student sees their courses on the dashboard and My Courses                    | #52        | Works                 |                                                                                                    |
| Admin assigns an instructor with teaching dates                               | #37        | Works                 | Recorded in the audit log. The button stays off if the end date is before the start.               |
| Instructor with no courses sees a clear message                               | #65        | Works                 |                                                                                                    |
| Instructor cannot open a course that is not theirs                            | #66        | Works                 |                                                                                                    |
| Instructor edits course details                                               | #67        | Works                 | An empty title is refused with a message.                                                          |
| Instructor uploads materials                                                  | #67        | Works                 | A PDF is accepted; a program file is refused with a message. Students see the file once published. |
| Instructor adds modules and lessons                                           | #67        | Works                 | Fixed since 7 December. Saved after a reload; students see them only once published.               |
| Instructor creates a course                                                   |             | Works                 | Fixed since 7 December. It starts as a draft; price and publishing are left to an admin.           |
| Assignment created by an instructor reaches students                          | #103       | **Does not work**     | There is no way to pick a course or publish, so it stays a draft.                                  |
| Overdue student is paused, told why, and reopened once the balance is cleared | #63, #120 | Works                 | The payment was imitated in the test database.                                                     |
| Student held by an admin                                                      | #63        | **Messages conflict** | One page says paying will not lift the hold; the payment page says paying restores access.         |
| Admin pages open and show data                                                | #103       | Works                 | Opening only; most admin actions were not tried.                                                   |
| Phone menu in all three portals                                               | #14        | Works                 |                                                                                                    |
| Admin Courses and Users pages on small screens                                | #14        | **Does not work**     | Tables spill off the side: both pages on phones, Courses on tablets too.                           |
| Student Certificates page when empty                                          |             | Works                 | Shows "You have no certificates yet."                                                              |
| Student Assignments page when empty                                           |             | **Does not work**     | Only a heading, with no "nothing here yet" message.                                                |
| Wrong password on any sign-in page                                            |             | **Does not work**     | The invalid credentials message disappears almost at once, when the page reloads.                  |

## What was not checked
- Real payments, sign-up emails and password reset.
- Submitting and grading assignments, issuing certificates, creating live sessions.
- Most admin create, edit and delete actions.
- Logged-in features on the live website.
- Database and other behind-the-scenes issues, which cannot be tested by clicking.

I also had to update the test log sheet on 16 December from this retest, with each problem added to its Defects tab as a draft. Some of the tests were automated and some were manually done. Manual testig showed two flaws whilst automated showed one flaw.
