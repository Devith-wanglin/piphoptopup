import { getActionCenterSummary } from '../../api/admin/actionCenter';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import { ISSUE_SEVERITIES, getIssueSeverity } from '../../utils/actionCenter';
import StatTile from './StatTile';

export default function ActionCenterSummary() {
  const { data: summary, error, isLoading, reload } = useFetch(getActionCenterSummary);

  if (!summary) {
    return <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />;
  }

  return (
    <dl className="grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-6">
      <StatTile label={kmAdmin.actionCenter.summary.active} value={summary.active} />
      <StatTile label={kmAdmin.actionCenter.summary.open} value={summary.open} />
      {ISSUE_SEVERITIES.map((severity) => (
        <StatTile key={severity} label={getIssueSeverity(severity).label} value={summary.by_severity?.[severity] ?? 0} />
      ))}
    </dl>
  );
}
