import { useState } from 'react';
import km from '../../locales/km';
import CheckboxCard from './CheckboxCard';
import CtaButton from './CtaButton';

/**
 * Lets the customer start over, but only after they confirm that this order was not paid.
 */
export default function NewOrderPrompt({ onConfirm }) {
  const [hasNotPaid, setHasNotPaid] = useState(false);

  return (
    <div className="space-y-3 rounded-2xl border border-warning/40 bg-warning/10 p-4 text-sm">
      <p className="font-semibold text-amber-300">{km.newOrder.dontPayTwice}</p>
      <CheckboxCard checked={hasNotPaid} onCheckedChange={setHasNotPaid}>
        {km.newOrder.notPaid}
      </CheckboxCard>
      <CtaButton disabled={!hasNotPaid} onClick={onConfirm}>
        {km.newOrder.create}
      </CtaButton>
    </div>
  );
}
