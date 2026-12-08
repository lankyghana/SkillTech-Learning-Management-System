// Help center content: four topic cards and the "Asked this week" list.

export type HelpQuestion = { question: string; answer: string }
export type HelpTopic = { title: string; icon: string; tint: string; questions: HelpQuestion[] }

export const SUPPORT_EMAIL = 'support@skilltechcohort.com'

export const HELP_TOPICS: HelpTopic[] = [
  {
    title: 'Enrolment',
    icon: 'topic-enrolment.svg',
    tint: 'bg-blue-50',
    questions: [
      {
        question: 'How do I pick a program?',
        answer: 'Browse the programs page, compare start dates and weekly time, then create an account. Our onboarding team can help you choose if you are unsure.',
      },
      {
        question: 'When does enrolment close?',
        answer: 'Each cohort shows its own start date. Enrolment closes a few days before the first class, so check the program page for the exact date.',
      },
      {
        question: 'Can I switch cohorts?',
        answer: 'Write to support before your cohort starts and we will move you to a later one if seats are available.',
      },
    ],
  },
  {
    title: 'Payments and installments',
    icon: 'topic-payments.svg',
    tint: 'bg-amber-50',
    questions: [
      {
        question: 'How do installments work?',
        answer: 'Your plan splits the fee into four parts. Each has a due date and 7 days of grace.',
      },
      {
        question: 'My payment is not showing',
        answer: 'A payment only counts once the provider confirms it, which can take a few minutes. If it still does not show, email support with your payment reference.',
      },
      {
        question: 'What happens if I pay late?',
        answer: 'After the 7-day grace period your course access is paused. Pay the installment and access returns as soon as the payment is confirmed.',
      },
    ],
  },
  {
    title: 'Courses and sessions',
    icon: 'topic-courses.svg',
    tint: 'bg-purple-50',
    questions: [
      {
        question: 'Where are the recordings?',
        answer: 'Inside each lesson, within 24 hours of the live class.',
      },
      {
        question: 'I missed a live class',
        answer: 'Watch the recording inside the lesson, then bring your questions to the next class or your Friday mentor check-in.',
      },
      {
        question: 'How do certificates work?',
        answer: 'Finish your course work and settle your fees, and your certificate appears in your dashboard when the cohort ends.',
      },
    ],
  },
  {
    title: 'Account access',
    icon: 'topic-account.svg',
    tint: 'bg-green-50',
    questions: [
      {
        question: 'I forgot my password',
        answer: 'Use "Forgot password" on the sign in page and we will email you a reset link. Support will never ask for your password.',
      },
      {
        question: 'Change my email',
        answer: 'Email support from the address on your account and tell us the new one. We confirm the change with both addresses.',
      },
      {
        question: 'My access is paused',
        answer: 'An installment passed its grace period. Pay it and access returns once confirmed.',
      },
    ],
  },
]

export const TOP_QUESTIONS: HelpQuestion[] = [
  { question: 'How do installments work?', answer: 'Your plan splits the fee into four parts. Each has a due date and 7 days of grace.' },
  { question: 'Why is my course access paused?', answer: 'An installment passed its grace period. Pay it and access returns once confirmed.' },
  { question: 'Where do I find recordings?', answer: 'Inside each lesson, within 24 hours of the live class.' },
]

export const QUICK_SEARCHES = [
  { label: 'Pay in installments', query: 'installments' },
  { label: 'Missed a class', query: 'missed' },
  { label: 'Reset password', query: 'password' },
  { label: 'Get my certificate', query: 'certificate' },
]

export const matchesQuery = (item: HelpQuestion, query: string) => {
  const q = query.trim().toLowerCase()
  if (!q) return true
  return `${item.question} ${item.answer}`.toLowerCase().includes(q)
}
