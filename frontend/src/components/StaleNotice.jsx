import km from '../locales/km';
import kmAdmin from '../locales/kmAdmin';
import { getErrorMessage } from '../utils/errorMessages';
import { formatKhTime } from '../utils/format';
import Alert from './Alert';
import Button from './Button';

/**
 * Shown above data that is still from an earlier time, because it could not be refreshed.
 */
export default function StaleNotice({ error, loadedAt, isLoading, onRetry }) {
  return (
    <Alert tone="warning">
      <p>{getErrorMessage(error)}</p>
      <p>{kmAdmin.common.staleData(formatKhTime(loadedAt))}</p>
      <Button size="small" variant="secondary" isLoading={isLoading} onClick={onRetry}>
        {km.common.tryAgain}
      </Button>
    </Alert>
  );
}
