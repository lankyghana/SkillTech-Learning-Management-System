import { forwardRef, useId, type InputHTMLAttributes, type ReactNode } from 'react'
import clsx from 'clsx'
import { publicAssetUrl } from '@/utils/assets'

// "Field / *" from the auth screens: a semibold label (with an optional link on the right),
// a soft slate input that turns blue on focus, then helper or error text.

interface Props extends InputHTMLAttributes<HTMLInputElement> {
  label: string
  /** Shown at the right of the label row, e.g. "Forgot password?". */
  labelAside?: ReactNode
  error?: string
  helperText?: string
  rightElement?: ReactNode
  /** Geist Mono value text (phone numbers). */
  mono?: boolean
}

export const AuthField = forwardRef<HTMLInputElement, Props>(
  ({ label, labelAside, error, helperText, rightElement, mono, id, className, ...props }, ref) => {
    const generatedId = useId()
    const inputId = id || generatedId
    const messageId = `${inputId}-message`

    return (
      <div className="flex w-full flex-col gap-2">
        <div className="flex items-start">
          <label htmlFor={inputId} className="text-sm font-semibold text-slate-900">
            {label}
          </label>
          <span className="flex-1" />
          {labelAside && <span className="text-sm">{labelAside}</span>}
        </div>
        <div className="relative">
          <input
            ref={ref}
            id={inputId}
            aria-invalid={error ? true : undefined}
            aria-describedby={error || helperText ? messageId : undefined}
            className={clsx(
              'w-full rounded-2xl border bg-slate-50 px-[18px] py-4 text-base leading-[normal] outline-none transition-[border-color,box-shadow,background-color] duration-200 placeholder:text-slate-400 focus:bg-white',
              mono ? 'font-portal-mono font-medium text-slate-600' : 'text-slate-900',
              error
                ? 'border-red-400 focus:border-red-500 focus:shadow-[0_0_0_1px_#ef4444,0_0_0_5px_rgba(239,68,68,0.12)]'
                : 'border-slate-200 hover:border-slate-300 focus:border-blue-600 focus:shadow-[0_0_0_1px_#2563eb,0_0_0_5px_rgba(37,99,235,0.12)]',
              rightElement && 'pr-14',
              className
            )}
            {...props}
          />
          {rightElement && <div className="absolute right-2 top-1/2 -translate-y-1/2">{rightElement}</div>}
        </div>
        {(helperText || error) && (
          <div id={messageId} className="flex flex-col gap-1">
            {helperText && <p className="text-[13px] text-slate-600">{helperText}</p>}
            {error && <p className="text-[13px] font-semibold text-red-600">{error}</p>}
          </div>
        )}
      </div>
    )
  }
)

AuthField.displayName = 'AuthField'

/** The eye button inside a password field. */
export const PasswordToggle = ({ shown, onToggle }: { shown: boolean; onToggle: () => void }) => (
  <button
    type="button"
    className="inline-flex size-11 items-center justify-center rounded-xl text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600"
    aria-label={shown ? 'Hide password' : 'Show password'}
    aria-pressed={shown}
    onClick={onToggle}
  >
    {shown ? (
      <svg aria-hidden="true" viewBox="0 0 20 20" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" strokeLinejoin="round">
        <path d="M8.82 8.82a1.67 1.67 0 0 0 2.36 2.36" />
        <path d="M14.4 14.39A7.5 7.5 0 0 1 10 15c-3 0-5.5-1.67-7.5-5 1.06-1.77 2.26-3.07 3.6-3.9M8.3 5.18A7.7 7.7 0 0 1 10 5c3 0 5.5 1.67 7.5 5-.56.93-1.15 1.72-1.79 2.37" />
        <path d="M2.5 2.5l15 15" />
      </svg>
    ) : (
      <img src={publicAssetUrl('/website/auth/eye.svg')} alt="" width={20} height={20} />
    )}
  </button>
)
