import { getAlertSummary } from '../../api/admin/alerts';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import StatTile from './StatTile';

export default function AlertSummary() {
  const { data: summary, error, isLoading, reload } = useFetch(getAlertSummary);

  if (!summary) {
    return <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />;
  }

  return (
    <dl className="grid grid-cols-3 gap-3">
      <StatTile label={kmAdmin.alerts.summary.open} value={summary.open} />
      <StatTile label={kmAdmin.alerts.summary.acknowledged} value={summary.acknowledged} />
      <StatTile label={kmAdmin.alerts.summary.critical} value={summary.critical_open} />
    </dl>
  );
}
