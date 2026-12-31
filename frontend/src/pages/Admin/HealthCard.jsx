import { Badge } from '@/components/ui/badge';
import Button from '../../components/Button';
import Card from '../../components/Card';
import DetailList from '../../components/DetailList';
import useSupplierRefresh from '../../hooks/useSupplierRefresh';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';
import { formatRobux, getStockReason, getStockStatus } from '../../utils/stock';
import PoolStock from './PoolStock';
import RefreshResult from './RefreshResult';

const VARIANTS = { HEALTHY: 'success', DEGRADED: 'warning', UNAVAILABLE: 'destructive', UNKNOWN: 'secondary' };

/**
 * The health of the API of a supplier. The stock below it is something else: a healthy supplier can be sold out.
 */
export default function HealthCard({ supplier, onChecked }) {
  // A server without routes only knows Instant Transfer.
  const pools = supplier.pools ?? (supplier.pool ? [supplier.pool] : []);
  const { isChecking, runs, error, start } = useSupplierRefresh(supplier.code, onChecked);

  return (
    <Card>
      <div className="flex flex-wrap items-center gap-3">
        <h2 className="text-lg font-bold">{supplier.name}</h2>
        <Badge variant={VARIANTS[supplier.health] ?? 'secondary'}>
          {kmAdmin.stock.apiHealth(kmAdmin.stock.healths[supplier.health] ?? supplier.health)}
        </Badge>
        <div className="ml-auto">
          <Button size="small" variant="secondary" isLoading={isChecking} onClick={start}>
            {isChecking ? kmAdmin.stock.checking : kmAdmin.stock.checkNow} <span className="sr-only">{supplier.name}</span>
          </Button>
        </div>
      </div>
      <RefreshResult runs={runs} error={error} />
      {pools.length > 0 ? (
        <>
          <div className="space-y-4 divide-y divide-border [&>*+*]:pt-4">
            {pools.map((pool) => (
              <PoolStock key={pool.route ?? 'pool'} pool={pool} />
            ))}
          </div>
          <p className="text-sm text-muted-foreground">{kmAdmin.stock.marketPoolHint(formatRobux(pools[0].low_stock))}</p>
        </>
      ) : (
        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
          {supplier.counts.map(({ status, total }) => (
            <div key={status}>
              <dt className="text-sm text-muted-foreground">{getStockStatus(status)}</dt>
              <dd className="text-2xl font-semibold">{total}</dd>
            </div>
          ))}
          <div>
            <dt className="text-sm text-muted-foreground">{kmAdmin.stock.stale}</dt>
            <dd className="text-2xl font-semibold">{supplier.stale}</dd>
          </div>
        </dl>
      )}
      <DetailList
        rows={[
          [kmAdmin.stock.lastError, supplier.last_error && getStockReason(supplier.last_error)],
          [kmAdmin.stock.lastSuccess, supplier.last_success_at ? formatKhTime(supplier.last_success_at) : kmAdmin.stock.neverChecked],
          [kmAdmin.stock.lastAttempt, formatKhTime(supplier.last_attempt_at)],
          [kmAdmin.stock.latency, supplier.latency_ms !== null && `${supplier.latency_ms.toLocaleString('en-US')} ms`],
          [kmAdmin.stock.freshFor, kmAdmin.stock.minutes(supplier.fresh_minutes)],
        ]}
      />
    </Card>
  );
}
