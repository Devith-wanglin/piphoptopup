/**
 * Label and value pairs. Rows without a value are left out.
 */
export default function DetailList({ rows }) {
  return (
    <dl className="divide-y divide-slate-100 text-sm">
      {rows
        .filter(([, value]) => value)
        .map(([label, value]) => (
          <div key={label} className="flex justify-between gap-4 py-2">
            <dt className="shrink-0 text-slate-500">{label}</dt>
            <dd className="min-w-0 break-words text-right font-medium">{value}</dd>
          </div>
        ))}
    </dl>
  );
}
