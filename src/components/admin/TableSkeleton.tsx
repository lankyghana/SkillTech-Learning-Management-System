/** Placeholder rows while a list loads. Announced once, not row by row. */
export const TableSkeleton = ({ label }: { label: string }) => (
  <div aria-busy="true" className="space-y-4 py-2">
    <span className="sr-only">{label}</span>
    {[0, 1, 2, 3].map((row) => (
      <div key={row} aria-hidden="true" className="h-10 animate-pulse rounded bg-slate-100" />
    ))}
  </div>
)
