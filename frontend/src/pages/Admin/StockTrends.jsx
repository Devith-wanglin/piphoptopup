import { lazy, Suspense, useCallback, useState } from 'react';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { getStockTrends } from '../../api/admin/inventory';
import EmptyState from '../../components/EmptyState';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import TrendTables from './TrendTables';

// Loaded on demand, because Recharts is larger than the rest of the admin panel.
const StockCharts = lazy(() => import('./StockCharts'));

const RANGES = [
  ['24h', kmAdmin.stock.lastDay],
  ['7d', kmAdmin.stock.lastWeek],
];

export default function StockTrends() {
  const [range, setRange] = useState('24h');
  const load = useCallback(() => getStockTrends(range), [range]);
  const { data: trends, error, isLoading, reload } = useFetch(load);
  const hasData = trends && (trends.pool.length > 0 || trends.checks.some(({ topix, limblox }) => topix.checks + limblox.checks > 0));

  return (
    <section aria-labelledby="trends" className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 id="trends" className="font-bold">
          {kmAdmin.stock.trends}
        </h2>
        <ToggleGroup
          type="single"
          variant="outline"
          aria-label={kmAdmin.stock.period}
          value={range}
          // A click on the chosen one sends an empty value.
          onValueChange={(next) => next && setRange(next)}
        >
          {RANGES.map(([value, label]) => (
            <ToggleGroupItem key={value} value={value}>
              {label}
            </ToggleGroupItem>
          ))}
        </ToggleGroup>
      </div>
      {!trends && <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />}
      {trends && !hasData && <EmptyState>{kmAdmin.stock.noTrends}</EmptyState>}
      {hasData && (
        <>
          <Suspense fallback={<div className="h-72" />}>
            <StockCharts trends={trends} />
          </Suspense>
          <TrendTables trends={trends} />
        </>
      )}
    </section>
  );
}
