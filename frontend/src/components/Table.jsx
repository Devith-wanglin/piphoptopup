/**
 * Table that scrolls sideways on small screens. `children` are the <tr> rows.
 * Without `relative`, hidden labels (`sr-only`) in the last columns would make the whole page wider on phones.
 */
export default function Table({ label, columns, children }) {
  return (
    <div className="relative overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200">
      <table aria-label={label} className="w-full text-left text-sm tabular-nums">
        <thead className="border-b border-slate-200 bg-slate-50 text-slate-600">
          <tr>
            {columns.map((column) => (
              <th key={column} scope="col" className="whitespace-nowrap px-4 py-3 font-semibold">
                {column}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">{children}</tbody>
      </table>
    </div>
  );
}
