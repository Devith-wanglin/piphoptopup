import { useState } from 'react';
import Table from '../../components/Table';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';
import { formatRobux } from '../../utils/stock';
import { SUPPLIER_OPTIONS } from '../../utils/suppliers';

/**
 * The numbers of the charts, for screen readers and for everybody who wants to read them exactly.
 */
export default function TrendTables({ trends }) {
  const [isOpen, setIsOpen] = useState(false);
  // The server only knows GameCore after its catalog was loaded.
  const suppliers = SUPPLIER_OPTIONS.filter(([code]) => trends.checks[0]?.[code]);
  const checkColumns = [
    kmAdmin.stock.time,
    ...suppliers.flatMap(([, name]) => [`${name}: ${kmAdmin.stock.latency}`, `${name}: ${kmAdmin.stock.failedChecks}`]),
  ];

  return (
    <details onToggle={(event) => setIsOpen(event.currentTarget.open)} className="space-y-4">
      <summary className="cursor-pointer rounded py-2 text-sm font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
        {kmAdmin.stock.asTable}
      </summary>
      {/* A week has hundreds of rows, so they only exist while somebody looks at them. */}
      {isOpen && (
        <>
          <Table label={kmAdmin.stock.poolChart} columns={[kmAdmin.stock.time, kmAdmin.stock.quantity]}>
            {trends.pool.map(({ at, quantity }, index) => (
              <tr key={index}>
                <td className="whitespace-nowrap px-4 py-2">{formatKhTime(at)}</td>
                <td className="px-4 py-2">{quantity === null ? kmAdmin.stock.statuses.API_ERROR : formatRobux(quantity)}</td>
              </tr>
            ))}
          </Table>
          <Table label={kmAdmin.stock.checks} columns={checkColumns}>
            {trends.checks
              .filter((bucket) => suppliers.some(([code]) => bucket[code].checks > 0))
              .map((bucket) => (
                <tr key={bucket.at}>
                  <td className="whitespace-nowrap px-4 py-2">{formatKhTime(bucket.at)}</td>
                  {suppliers.flatMap(([code]) => [
                    <td key={`${code}-latency`} className="px-4 py-2">
                      {bucket[code].latency_ms === null ? '-' : `${bucket[code].latency_ms} ms`}
                    </td>,
                    <td key={`${code}-failed`} className="px-4 py-2">
                      {bucket[code].failed} / {bucket[code].checks}
                    </td>,
                  ])}
                </tr>
              ))}
          </Table>
        </>
      )}
    </details>
  );
}
