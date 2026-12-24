import km from '../locales/km';
import { getErrorMessage } from '../utils/errorMessages';
import Alert from './Alert';
import Button from './Button';
import Spinner from './Spinner';

/**
 * Shown in place of data that is still loading or could not be loaded.
 */
export default function FetchStatus({ isLoading, error, onRetry }) {
  if (isLoading) {
    return (
      <p role="status" className="flex items-center gap-2 py-6 text-slate-600">
        <Spinner /> {km.common.loading}
      </p>
    );
  }

  return (
    <Alert>
      <p>{getErrorMessage(error)}</p>
      <Button size="small" variant="secondary" onClick={onRetry}>
        {km.common.tryAgain}
      </Button>
    </Alert>
  );
}
