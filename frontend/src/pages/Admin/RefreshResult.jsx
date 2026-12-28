import Alert from '../../components/Alert';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { getStockReason } from '../../utils/stock';

const count = (runs, status) => runs.filter((run) => run.status === status).length;

/**
 * What really became of a check that an admin has started.
 */
export default function RefreshResult({ runs, error }) {
  if (error) {
    return <Alert>{kmAdmin.stock.errors[error.code] ?? getErrorMessage(error)}</Alert>;
  }
  if (!runs) {
    return null;
  }

  const succeeded = count(runs, 'succeeded');
  const problems = [...new Set(runs.filter((run) => run.error_category).map((run) => getStockReason(run.error_category)))];

  if (count(runs, 'queued') + count(runs, 'running') > 0) {
    return <Alert tone="warning">{kmAdmin.stock.stillWaiting}</Alert>;
  }

  const changed = runs.reduce((sum, run) => sum + (run.products_changed ?? 0), 0);

  return (
    <Alert tone={succeeded === runs.length ? 'success' : 'warning'}>
      <p>{kmAdmin.stock.result(succeeded, runs.length)}</p>
      {succeeded > 0 && <p>{kmAdmin.stock.changed(changed)}</p>}
      {problems.map((problem) => (
        <p key={problem}>{problem}</p>
      ))}
    </Alert>
  );
}
