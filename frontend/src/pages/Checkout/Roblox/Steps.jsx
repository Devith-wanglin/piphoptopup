/** A short manual with numbers. */
export default function Steps({ steps }) {
  return (
    <ol className="space-y-3 text-sm">
      {steps.map((step, index) => (
        <li key={step} className="flex gap-3">
          <span
            aria-hidden="true"
            className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/20 text-xs font-bold text-accent-foreground"
          >
            {index + 1}
          </span>
          <span className="min-w-0">{step}</span>
        </li>
      ))}
    </ol>
  );
}
