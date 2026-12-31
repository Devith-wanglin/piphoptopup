import { TriangleAlertIcon } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import km from '../../locales/km';
import { INSTANT } from '../../utils/robux';

/**
 * What a customer has to know before paying for Robux. Nobody can take them back from a wrong account.
 */
export default function RobuxNotice({ username, route }) {
  const rules = route === INSTANT ? [km.robux.ageCheck, km.robux.twoStep, km.robux.check] : [km.robuxRoutes[route].wait];

  return (
    <Alert role="note" variant="warning">
      <TriangleAlertIcon aria-hidden="true" />
      <AlertTitle>{km.robux.title}</AlertTitle>
      <AlertDescription>
        <ul className="list-disc space-y-1.5 pl-4">
          <li>{km.robux.toAccount(username)}</li>
          {rules.map((rule) => (
            <li key={rule}>{rule}</li>
          ))}
        </ul>
      </AlertDescription>
    </Alert>
  );
}
