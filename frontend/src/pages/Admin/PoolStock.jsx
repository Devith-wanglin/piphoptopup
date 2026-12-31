import { Badge } from '@/components/ui/badge';
import kmAdmin from '../../locales/kmAdmin';
import { formatCost, formatRobux, getStockReason } from '../../utils/stock';
import FreshnessLabel from './FreshnessLabel';
import StockBadge from './StockBadge';

/**
 * The stock of one route of Robux, which all customers of LimbLox share. It must never look like a number of packages.
 */
export default function PoolStock({ pool }) {
  const isOldNumber = pool.status === 'API_ERROR';

  return (
    <div className="space-y-2">
      <p className="flex flex-wrap items-center gap-2 font-semibold">
        {pool.name ?? 'Instant Transfer'}
        {pool.is_paused && <Badge variant="outline">{kmAdmin.packages.paused}</Badge>}
      </p>
      <p className="flex flex-wrap items-center gap-3">
        <span className="text-2xl font-semibold">
          {pool.quantity === null ? kmAdmin.stock.noQuantity : formatRobux(pool.quantity)}
        </span>
        <StockBadge status={pool.status} />
      </p>
      {isOldNumber && (
        <p className="text-sm font-medium text-warning">
          {getStockReason(pool.reason)}
          {pool.quantity !== null && ` · ${kmAdmin.stock.lastKnown}`}
        </p>
      )}
      <p className="text-sm">
        <FreshnessLabel observedAt={pool.observed_at} isStale={pool.is_stale} />
      </p>
      {pool.max_per_order !== null && (
        <p className="text-sm text-muted-foreground">
          {kmAdmin.stock.maxPerOrder(formatRobux(pool.max_per_order))}
          {pool.cost_usd !== null && ` · ${formatCost(pool.cost_usd, true)}`}
        </p>
      )}
    </div>
  );
}
