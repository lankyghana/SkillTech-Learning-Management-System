import { useEffect, useState, type ReactNode } from 'react'
import clsx from 'clsx'
import { Reveal } from '@/components/website/Reveal'
import { Accent, Eyebrow } from '@/components/website/SectionTitle'
import { Container, PageTitle } from '@/components/website/info/InfoShared'
import { publicAssetUrl } from '@/utils/assets'

// "Website / Privacy policy" (Figma 159:947): header with a PDF button, then an "On this page"
// list beside the policy. The list highlights the section in view and jumps to it on click.

const List = ({ items }: { items: string[] }) => (
  <ul className="list-disc space-y-1.5 pl-6 marker:text-slate-400">
    {items.map((item) => (
      <li key={item}>{item}</li>
    ))}
  </ul>
)

const SupportLink = () => (
  <a className="font-medium text-blue-600 underline-offset-2 hover:underline" href="mailto:support@skilltechcohort.com">
    support@skilltechcohort.com
  </a>
)

type Section = { id: string; nav: string; title: string; body: ReactNode }

const SECTIONS: Section[] = [
  {
    id: 'information-we-collect',
    nav: 'Information we collect',
    title: 'Information we collect',
    body: (
      <>
        <p>We collect information that helps us deliver structured cohort-based learning, manage enrollments, process payments, and support learners effectively.</p>
        <h3 className="font-portal pt-2 text-[19px] font-semibold text-slate-900">Information you provide</h3>
        <p>When you register or interact with SkillTech Cohort, we may collect:</p>
        <List items={['Full name', 'Email address', 'Phone number', 'Password (securely encrypted)', 'Course enrollment details', 'Payment and transaction references', 'Messages or support requests you submit']} />
        <h3 className="font-portal pt-2 text-[19px] font-semibold text-slate-900">Automatically collected information</h3>
        <p>When you use our platform, we may automatically collect:</p>
        <List items={['Device type and browser information', 'IP address and approximate location', 'Pages visited and actions taken on the platform', 'Login timestamps and session activity']} />
      </>
    ),
  },
  {
    id: 'how-we-use-it',
    nav: 'How we use it',
    title: 'How we use it',
    body: (
      <>
        <p>We use your information to:</p>
        <List
          items={[
            'Create and manage learner and instructor accounts',
            'Enroll learners into selected cohorts',
            'Process payments and confirm enrollments',
            'Deliver course content, live sessions, and resources',
            'Send enrollment confirmations, reminders, and important updates',
            'Track progress, outcomes, and certifications',
            'Improve platform performance and user experience',
            'Comply with legal and regulatory obligations',
          ]}
        />
        <p>We do not sell or rent your personal data.</p>
      </>
    ),
  },
  {
    id: 'payments',
    nav: 'Payments',
    title: 'Payments',
    body: (
      <>
        <p>All payments on SkillTech Cohort are processed through secure third-party payment providers configured by platform administrators (e.g., Paystack).</p>
        <List items={['We do not store card details on our servers', 'Payment providers receive only the data required to complete transactions', 'Payment references are stored for verification, auditing, and support purposes']} />
      </>
    ),
  },
  {
    id: 'cookies',
    nav: 'Cookies',
    title: 'Cookies and tracking technologies',
    body: (
      <>
        <p>We use cookies and similar technologies to:</p>
        <List items={['Maintain secure user sessions', 'Remember preferences', 'Analyze usage patterns to improve the platform']} />
        <p>You may control cookies through your browser settings, but disabling them may affect platform functionality.</p>
      </>
    ),
  },
  {
    id: 'sharing',
    nav: 'Sharing and disclosure',
    title: 'Data sharing and disclosure',
    body: (
      <>
        <p>We may share your information only in the following cases:</p>
        <List
          items={[
            'With service providers who support hosting, email delivery, payments, or analytics',
            'When required by law, regulation, or legal process',
            'To protect the rights, safety, or integrity of SkillTech Cohort and its users',
          ]}
        />
        <p>All partners are required to maintain appropriate data protection standards.</p>
      </>
    ),
  },
  {
    id: 'retention-and-security',
    nav: 'Retention and security',
    title: 'Data retention and security',
    body: (
      <>
        <p>We retain personal data only as long as necessary to fulfil educational and operational purposes and to meet legal, accounting, and compliance requirements. When data is no longer required, it is securely deleted or anonymized.</p>
        <p>We implement industry-standard security measures, including:</p>
        <List items={['Encrypted storage of sensitive data', 'Secure authentication mechanisms', 'Restricted administrative access', 'Regular system monitoring and updates']} />
        <p>Despite our efforts, no system is 100% secure, and users are encouraged to protect their login credentials.</p>
      </>
    ),
  },
  {
    id: 'your-rights',
    nav: 'Your rights',
    title: 'Your rights',
    body: (
      <>
        <p>Depending on your location, you may have the right to:</p>
        <List
          items={[
            'Access the personal data we hold about you',
            'Request corrections to inaccurate information',
            'Request deletion of your account and data (subject to legal obligations)',
            'Withdraw consent for certain communications',
          ]}
        />
        <p>
          Write to <SupportLink /> and we reply within 30 days.
        </p>
      </>
    ),
  },
  {
    id: 'children-and-links',
    nav: 'Children and third parties',
    title: "Children's privacy and third-party links",
    body: (
      <>
        <p>SkillTech Cohort does not knowingly collect personal data from individuals under the age of 18. If you believe a minor has provided personal data, please contact us immediately.</p>
        <p>Our platform may contain links to third-party websites or services. We are not responsible for the privacy practices or content of those external sites.</p>
      </>
    ),
  },
  {
    id: 'terms',
    nav: 'Terms of use',
    title: 'Terms of use',
    body: (
      <>
        <p>By creating an account or enrolling in a cohort, you agree to use SkillTech Cohort for your own learning and to keep your login details private.</p>
        <List
          items={[
            'Course access starts on your cohort start date and depends on your payment status',
            'Installments that pass their grace period pause course access until they are paid',
            'Payments and enrollment decisions follow platform rules and cannot be bypassed through support requests',
            'Course materials and recordings are for enrolled learners and may not be shared or resold',
          ]}
        />
      </>
    ),
  },
  {
    id: 'changes',
    nav: 'Changes to this policy',
    title: 'Changes to this policy',
    body: <p>We may update this Privacy Policy from time to time to reflect platform changes or legal requirements. Updates will be posted on this page with a revised last updated date.</p>,
  },
  {
    id: 'contact-us',
    nav: 'Contact us',
    title: 'Contact us',
    body: (
      <>
        <p>If you have questions or concerns about this Privacy Policy or how your data is handled, contact us at:</p>
        <p>
          <span className="font-semibold text-slate-900">Email:</span> <SupportLink />
          <br />
          <span className="font-semibold text-slate-900">Website:</span>{' '}
          <a className="font-medium text-blue-600 underline-offset-2 hover:underline" href="https://www.skilltechcohort.com" target="_blank" rel="noreferrer">
            https://www.skilltechcohort.com
          </a>
        </p>
      </>
    ),
  },
]

const useActiveSection = (ids: string[]) => {
  const [active, setActive] = useState(ids[0])

  useEffect(() => {
    if (typeof IntersectionObserver === 'undefined') return
    const observer = new IntersectionObserver(
      (entries) => {
        const visible = entries.filter((entry) => entry.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)
        if (visible[0]) setActive(visible[0].target.id)
      },
      { rootMargin: '-120px 0px -60% 0px' }
    )
    ids.forEach((id) => {
      const node = document.getElementById(id)
      if (node) observer.observe(node)
    })
    return () => observer.disconnect()
  }, [ids])

  return [active, setActive] as const
}

const SECTION_IDS = SECTIONS.map((section) => section.id)

export const PrivacyPolicy = () => {
  const [active, setActive] = useActiveSection(SECTION_IDS)

  // The footer links to /privacy-policy#terms; jump there once the page has rendered.
  useEffect(() => {
    const hash = window.location.hash.slice(1)
    if (!hash) return
    const node = document.getElementById(hash)
    if (node) {
      node.scrollIntoView({ block: 'start' })
      setActive(hash)
    }
  }, [setActive])

  return (
    <div className="bg-white font-portal">
      {/* Header */}
      <section className="bg-slate-50">
        <Container className="pb-12 pt-10">
          <Reveal className="flex flex-col gap-6 sm:flex-row sm:items-end">
            <div className="flex flex-1 flex-col gap-3">
              <Eyebrow>Legal</Eyebrow>
              <PageTitle>
                Privacy <Accent>policy</Accent>
              </PageTitle>
              <p className="font-portal-mono text-[13px] font-medium text-slate-600">Effective 1 January 2026. Last updated 1 January 2026.</p>
            </div>
            <button
              type="button"
              onClick={() => window.print()}
              className="inline-flex items-center gap-2 self-start rounded-full border border-slate-300 bg-white px-[18px] py-3 text-[14px] font-semibold text-slate-900 transition-[transform,box-shadow] duration-300 hover:-translate-y-0.5 hover:shadow-[0_12px_24px_-16px_rgba(15,23,42,0.45)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 motion-reduce:transition-none sm:self-auto print:hidden"
            >
              <img src={publicAssetUrl('/website/info/icon-download.svg')} alt="" width={18} height={18} />
              Download PDF
            </button>
          </Reveal>
        </Container>
      </section>

      {/* Body */}
      <Container className="flex flex-col gap-10 pb-16 pt-10 lg:flex-row lg:gap-20 lg:pb-24 lg:pt-14">
        <nav aria-label="On this page" className="lg:w-[280px] lg:shrink-0 print:hidden">
          <div className="lg:sticky lg:top-28">
            <p className="mb-3 text-[13px] font-semibold text-slate-600">On this page</p>
            <ul className="flex gap-1 overflow-x-auto pb-1 [scrollbar-width:none] lg:flex-col lg:overflow-visible lg:pb-0">
              {SECTIONS.map((section) => (
                <li key={section.id} className="shrink-0">
                  <a
                    href={`#${section.id}`}
                    onClick={() => setActive(section.id)}
                    aria-current={active === section.id ? 'location' : undefined}
                    className={clsx(
                      'block whitespace-nowrap rounded-[14px] px-3.5 py-[11px] text-[15px] transition-colors duration-200 motion-reduce:transition-none',
                      active === section.id ? 'bg-blue-50 font-semibold text-blue-600' : 'text-slate-700 hover:bg-slate-50 hover:text-slate-900'
                    )}
                  >
                    {section.nav}
                  </a>
                </li>
              ))}
            </ul>
          </div>
        </nav>

        <div className="flex min-w-0 flex-1 flex-col gap-9">
          <Reveal>
            <p className="text-[21px] font-light leading-[1.45] text-slate-900 sm:text-[26px]">
              SkillTech Cohort respects your privacy. This policy explains what we collect when you use our website, enrol in a cohort or use our portals.
            </p>
          </Reveal>
          {SECTIONS.map((section) => (
            <section key={section.id} id={section.id} aria-labelledby={`${section.id}-title`} className="scroll-mt-28 border-t border-slate-200 pt-7">
              <h2 id={`${section.id}-title`} className="font-portal text-[22px] font-semibold tracking-[-0.01em] text-slate-900 sm:text-[24px]">
                {section.title}
              </h2>
              <div className="mt-3 space-y-4 text-[16px] leading-[1.65] text-slate-700 sm:text-[17px]">{section.body}</div>
            </section>
          ))}
        </div>
      </Container>
    </div>
  )
}
