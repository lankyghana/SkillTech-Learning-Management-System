// A very light moving backdrop for the top of the home page: a fine grid of dots with a soft
// diagonal light sweeping across it, top-left to bottom-right, over and over (see .site-dots),
// plus a faint blue glow in the corner. It fades out before the photo panels, is hidden from
// screen readers, and stands still for visitors who prefer reduced motion.

export const HeroBackdrop = () => (
  <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 overflow-hidden [mask-image:linear-gradient(to_bottom,black_0%,black_50%,transparent_92%)]">
    <div className="site-glow absolute -right-[12%] -top-[25%] size-[560px] rounded-full bg-blue-100/70 blur-[120px] sm:size-[720px]" />
    <div className="site-dots absolute inset-0" />
  </div>
)
