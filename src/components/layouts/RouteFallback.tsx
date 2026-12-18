// What a portal shows in its content area while the next page's code arrives. The sidebar and header
// stay where they are, so a click is answered at once instead of the old page lingering.
export function RouteFallback() {
  return (
    <div role="status" aria-busy="true" aria-label="Loading the page" className="space-y-4">
      <div className="h-8 w-56 animate-pulse rounded-xl bg-slate-200" />
      <div className="h-4 w-80 max-w-full animate-pulse rounded-lg bg-slate-200" />
      <div className="grid gap-3 sm:grid-cols-3">
        {[0, 1, 2].map((card) => (
          <div key={card} className="h-24 animate-pulse rounded-[20px] bg-slate-200" />
        ))}
      </div>
      <div className="space-y-2">
        {[0, 1, 2, 3, 4].map((row) => (
          <div key={row} className="h-12 animate-pulse rounded-2xl bg-slate-200" />
        ))}
      </div>
    </div>
  )
}
