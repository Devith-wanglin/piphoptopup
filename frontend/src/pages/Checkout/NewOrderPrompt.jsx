import { useState } from 'react';
import Button from '../../components/Button';
import km from '../../locales/km';

/**
 * Lets the customer start over, but only after they confirm that this order was not paid.
 */
export default function NewOrderPrompt({ onConfirm }) {
  const [hasNotPaid, setHasNotPaid] = useState(false);

  return (
    <div className="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
      <p className="font-semibold">{km.newOrder.dontPayTwice}</p>
      <label className="flex items-center gap-3 py-1">
        <input
          type="checkbox"
          checked={hasNotPaid}
          onChange={(event) => setHasNotPaid(event.target.checked)}
          className="h-5 w-5 shrink-0 accent-indigo-600"
        />
        {km.newOrder.notPaid}
      </label>
      <Button disabled={!hasNotPaid} onClick={onConfirm}>
        {km.newOrder.create}
      </Button>
    </div>
  );
}
