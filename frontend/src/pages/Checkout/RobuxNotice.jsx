import { TriangleAlertIcon } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import km from '../../locales/km';

/**
 * What a customer has to know before paying for Robux. Nobody can take them back from a wrong account.
 */
export default function RobuxNotice({ username }) {
  return (
    <Alert role="note" variant="warning">
      <TriangleAlertIcon aria-hidden="true" />
      <AlertTitle>{km.robux.title}</AlertTitle>
      <AlertDescription>
        <ul className="list-disc space-y-1.5 pl-4">
          <li>{km.robux.toAccount(username)}</li>
          <li>{km.robux.twoStep}</li>
          <li>{km.robux.gamepass}</li>
          <li>{km.robux.pending}</li>
        </ul>
      </AlertDescription>
    </Alert>
  );
}
