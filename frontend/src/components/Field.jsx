/**
 * Labelled form field. `as` may also be 'select' or 'textarea'. `onChange` receives the text, not the event.
 */
export default function Field({ as: Control = 'input', id, label, error, onChange, children, ...controlProps }) {
  return (
    <div>
      <label htmlFor={id} className="block text-sm font-medium text-slate-700">
        {label}
      </label>
      <Control
        {...controlProps}
        id={id}
        aria-invalid={Boolean(error)}
        aria-describedby={error ? `${id}-error` : undefined}
        onChange={(event) => onChange(event.target.value)}
        className={`mt-1 min-h-12 w-full rounded-xl border bg-white px-3 py-2 text-base placeholder:text-slate-400 focus:border-indigo-600 focus:outline-none focus:ring-1 focus:ring-indigo-600 disabled:bg-slate-100 ${error ? 'border-red-500' : 'border-slate-300'}`}
      >
        {children}
      </Control>
      {error && (
        <p id={`${id}-error`} className="mt-1 text-sm text-red-700">
          {error}
        </p>
      )}
    </div>
  );
}
