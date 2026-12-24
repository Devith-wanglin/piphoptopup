import { CircleAlertIcon, RotateCwIcon } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import km from '../../locales/km';
import { getErrorMessage } from '../../utils/errorMessages';

/**
 * Explains an error of the API. With `onRetry` it also has a button to try again.
 */
export default function ErrorAlert({ error, onRetry }) {
  return (
    <Alert variant="destructive" className="animate-rise">
      <CircleAlertIcon aria-hidden="true" />
      <AlertDescription className="flex flex-col items-start gap-3">
        {getErrorMessage(error)}
        {onRetry && (
          <Button variant="outline" size="md" onClick={onRetry} className="text-foreground">
            <RotateCwIcon aria-hidden="true" />
            {km.common.tryAgain}
          </Button>
        )}
      </AlertDescription>
    </Alert>
  );
}
