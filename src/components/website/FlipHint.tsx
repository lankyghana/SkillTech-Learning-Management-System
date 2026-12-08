import clsx from 'clsx'

// The handwritten note next to flip cards. Mouse users are told to hover; touch screens (no
// hover) are told to tap, since that is how the cards turn over there (see useTapToFlip).
export const FlipHint = ({ className }: { className?: string }) => (
  <p aria-hidden="true" className={clsx("font-['Caveat',cursive] text-[28px] font-bold leading-none text-blue-600", className)}>
    <span className="[@media(hover:none)]:hidden">hover a card, it flips</span>
    <span className="hidden [@media(hover:none)]:inline">tap a card to flip it</span>
  </p>
)
