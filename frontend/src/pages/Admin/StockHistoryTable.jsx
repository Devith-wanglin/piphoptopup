import Table from '../../components/Table';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';
import { formatCost, formatRobux, getStockReason } from '../../utils/stock';
import { getSupplierName } from '../../utils/suppliers';
import StockBadge from './StockBadge';

const COLUMNS = [
  kmAdmin.stock.time,
  kmAdmin.suppliers.product,
  kmAdmin.stock.change,
  kmAdmin.stock.quantity,
  kmAdmin.common.cost,
];

// All Robux packages share one pool, and nobody reads 17 names.
const MAX_NAMES = 3;

const formatPackages = (names) =>
  names.length > MAX_NAMES
    ? `${names.slice(0, MAX_NAMES).join(', ')} ${kmAdmin.stock.more(names.length - MAX_NAMES)}`
    : names.join(', ');

export default function StockHistoryTable({ changes }) {
  return (
    <Table label={kmAdmin.nav.stockHistory} columns={COLUMNS}>
      {changes.map((change) => (
        <tr key={change.id}>
          <td className="whitespace-nowrap px-4 py-3">{formatKhTime(change.observed_at)}</td>
          <td className="px-4 py-3">
            <span className="block whitespace-nowrap font-semibold">{change.product_code}</span>
            <span className="block text-muted-foreground">{getSupplierName(change.supplier)}</span>
            <span className="block max-w-56 text-xs text-muted-foreground">{formatPackages(change.packages)}</span>
          </td>
          <td className="px-4 py-3">
            {change.kind === 'cost' ? (
              <span className="font-medium">{kmAdmin.stock.newCost}</span>
            ) : (
              <span className="inline-flex flex-wrap items-center gap-2">
                {change.previous_status !== change.status && (
                  <>
                    <StockBadge status={change.previous_status} />
                    <span aria-hidden="true">→</span>
                    <span className="sr-only">{kmAdmin.stock.becomes}</span>
                  </>
                )}
                <StockBadge status={change.status} />
              </span>
            )}
            {getStockReason(change.reason) && (
              <span className="mt-1 block text-xs text-muted-foreground">{getStockReason(change.reason)}</span>
            )}
          </td>
          <td className="px-4 py-3">
            {change.quantity === null ? (
              '-'
            ) : (
              <>
                <span className="block whitespace-nowrap">{formatRobux(change.quantity)}</span>
                {change.is_shared_pool && <span className="block text-xs text-muted-foreground">{kmAdmin.stock.sharedByAll}</span>}
              </>
            )}
          </td>
          <td className="whitespace-nowrap px-4 py-3">{formatCost(change.cost_usd, change.is_shared_pool) ?? '-'}</td>
        </tr>
      ))}
    </Table>
  );
}
