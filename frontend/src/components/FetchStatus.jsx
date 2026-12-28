import { LockIcon } from 'lucide-react';
import km from '../locales/km';
import { getErrorMessage } from '../utils/errorMessages';
import Alert from './Alert';
import Button from './Button';
import EmptyState from './EmptyState';
import Spinner from './Spinner';

/**
 * Shown in place of data that is still loading, could not be loaded, or is not for this account.
 */
export default function FetchStatus({ isLoading, error, onRetry }) {
  if (isLoading) {
    return (
      <p role="status" className="flex items-center gap-2 py-6 text-slate-600">
        <Spinner /> {km.common.loading}
      </p>
    );
  }

  // Trying again cannot help here.
  if (error.code === 'FORBIDDEN') {
    return (
      <div role="alert">
        <EmptyState icon={LockIcon}>{getErrorMessage(error)}</EmptyState>
      </div>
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
