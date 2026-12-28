import { Link } from 'react-router-dom';
import Table from '../../components/Table';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { getGameName } from '../../utils/games';
import { formatCost, formatRobux, getStockReason } from '../../utils/stock';
import { getSupplierName } from '../../utils/suppliers';
import FreshnessLabel from './FreshnessLabel';
import StockBadge from './StockBadge';

const COLUMNS = [
  km.fields.package,
  kmAdmin.order.supplier,
  kmAdmin.common.status,
  kmAdmin.stock.quantity,
  kmAdmin.common.cost,
  kmAdmin.stock.observedAt,
  kmAdmin.nav.stockHistory,
];

const getHistoryPath = ({ supplier, product_code: code }) =>
  `/admin/inventory/history?${new URLSearchParams({ q: code, supplier })}`;

export default function StockTable({ items }) {
  return (
    <Table label={kmAdmin.nav.stock} columns={COLUMNS}>
      {items.map((item) => (
        <tr key={item.id} className={item.package.is_active ? '' : 'bg-muted/50'}>
          <td className="px-4 py-3">
            <span className="block font-semibold">{item.package.name}</span>
            <span className="block text-muted-foreground">{getGameName(item.package.game)}</span>
            <span className="block whitespace-nowrap text-muted-foreground">{item.package.primary_sku}</span>
            {!item.package.is_active && <span className="text-muted-foreground">{kmAdmin.packages.inactive}</span>}
          </td>
          <td className="px-4 py-3">{getSupplierName(item.supplier)}</td>
          <td className="px-4 py-3">
            <StockBadge status={item.status} />
            {getStockReason(item.reason) && (
              <span className="mt-1 block max-w-48 text-xs text-muted-foreground">{getStockReason(item.reason)}</span>
            )}
            {item.exceeds_pool && <span className="mt-1 block max-w-48 text-xs font-semibold text-warning">{kmAdmin.stock.exceedsPool}</span>}
          </td>
          <td className="px-4 py-3">
            {item.quantity === null ? (
              <span className="text-muted-foreground">{kmAdmin.stock.noQuantity}</span>
            ) : (
              <>
                <span className="block whitespace-nowrap">{formatRobux(item.quantity)}</span>
                {item.is_shared_pool && <span className="block max-w-48 text-xs text-muted-foreground">{kmAdmin.stock.sharedByAll}</span>}
                {item.status === 'API_ERROR' && <span className="block text-xs text-warning">{kmAdmin.stock.lastKnown}</span>}
              </>
            )}
          </td>
          <td className="whitespace-nowrap px-4 py-3">{formatCost(item.cost_usd, item.is_shared_pool) ?? '-'}</td>
          <td className="px-4 py-3">
            <FreshnessLabel observedAt={item.observed_at} isStale={item.is_stale} />
          </td>
          <td className="px-4 py-3">
            <Link to={getHistoryPath(item)} className="font-semibold text-indigo-700 hover:underline">
              {kmAdmin.stock.show}{' '}
              <span className="sr-only">
                {item.package.name} {getSupplierName(item.supplier)}
              </span>
            </Link>
          </td>
        </tr>
      ))}
    </Table>
  );
}
