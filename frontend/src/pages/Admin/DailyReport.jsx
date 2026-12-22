import { useCallback } from 'react';
import { getDailyReport } from '../../api/admin/reports';
import FetchStatus from '../../components/FetchStatus';
import Table from '../../components/Table';
import useFetch from '../../hooks/useFetch';
import { formatUsd } from '../../utils/format';
import { getGameName } from '../../utils/games';
import StatTile from './StatTile';

export default function DailyReport({ date }) {
  const load = useCallback(() => getDailyReport(date), [date]);
  const { data: report, error, isLoading, reload } = useFetch(load);

  if (!report) {
    return <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />;
  }

  const games = Object.entries(report.by_game);

  return (
    <>
      <h2 className="font-bold">Completed on this day</h2>
      <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatTile label="Revenue" value={formatUsd(report.revenue_usd)} />
        <StatTile label="Cost" value={formatUsd(report.cost_usd)} />
        <StatTile label="Profit" value={formatUsd(report.profit_usd)} />
        <StatTile label="Completed orders" value={report.orders_completed} />
      </dl>
      {games.length === 0 ? (
        <p className="text-slate-600">No order was completed on this day.</p>
      ) : (
        <Table label="Completed orders by game" columns={['Game', 'Orders', 'Revenue', 'Profit']}>
          {games.map(([slug, totals]) => (
            <tr key={slug}>
              <td className="px-4 py-3 font-semibold">{getGameName(slug)}</td>
              <td className="px-4 py-3">{totals.orders}</td>
              <td className="px-4 py-3">{formatUsd(totals.revenue_usd)}</td>
              <td className="px-4 py-3">{formatUsd(totals.profit_usd)}</td>
            </tr>
          ))}
        </Table>
      )}
      <h2 className="font-bold">Created on this day</h2>
      <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatTile label="In manual review" value={report.orders_manual_review} />
        <StatTile label="Failed or never paid" value={report.orders_failed} />
      </dl>
    </>
  );
}
