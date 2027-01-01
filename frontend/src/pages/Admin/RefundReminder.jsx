import { TriangleAlertIcon } from 'lucide-react';
import Alert from '../../components/Alert';
import kmAdmin from '../../locales/kmAdmin';

/** What to check before paying a customer back. On every order, because customers also ask about completed ones. */
export default function RefundReminder() {
  return (
    <Alert tone="warning" role="note">
      <p className="flex gap-2 font-semibold">
        <TriangleAlertIcon aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
        {kmAdmin.refundReminder.title}
      </p>
      <ol className="list-[khmer] space-y-1 pl-6">
        {kmAdmin.refundReminder.steps.map((step) => (
          <li key={step}>{step}</li>
        ))}
      </ol>
    </Alert>
  );
}
