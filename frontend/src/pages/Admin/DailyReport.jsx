import { useCallback } from 'react';
import { getDailyReport } from '../../api/admin/reports';
import FetchStatus from '../../components/FetchStatus';
import Table from '../../components/Table';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatCode } from '../../utils/codes';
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
      <h2 className="font-bold">{kmAdmin.report.completed}</h2>
      <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatTile label={kmAdmin.common.revenue} value={formatUsd(report.revenue_usd)} />
        <StatTile label={kmAdmin.common.cost} value={formatUsd(report.cost_usd)} />
        <StatTile label={kmAdmin.common.profit} value={formatUsd(report.profit_usd)} />
        <StatTile label={kmAdmin.report.completedOrders} value={report.orders_completed} />
      </dl>
      {games.length === 0 ? (
        <p className="text-slate-600">{kmAdmin.report.noneCompleted}</p>
      ) : (
        <Table
          label={kmAdmin.report.completedByGame}
          columns={[km.fields.game, kmAdmin.nav.orders, kmAdmin.common.revenue, kmAdmin.common.profit]}
        >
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
      <h2 className="font-bold">{kmAdmin.report.created}</h2>
      <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatTile label={formatCode('manual_review')} value={report.orders_manual_review} />
        <StatTile label={kmAdmin.report.failed} value={report.orders_failed} />
      </dl>
    </>
  );
}
