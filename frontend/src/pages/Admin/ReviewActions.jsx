import { useState } from 'react';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import SettleOrderModal from './SettleOrderModal';

const REASONS = {
  late_payment: 'The customer paid after the QR had expired.',
  amount_mismatch: 'The payment does not match the amount or the currency of the order.',
  supplier_failed: 'The customer paid, but the supplier could not deliver.',
};

export default function ReviewActions({ order, onSettled }) {
  const [status, setStatus] = useState(null);

  return (
    <>
      <Alert tone="warning">
        <p className="font-semibold">{REASONS[order.failure_reason] ?? 'This order needs a decision.'}</p>
        <p>
          Deliver the top-up by hand or refund the customer. Then record here what you did. The app does neither of them
          for you.
        </p>
        <div className="flex flex-wrap gap-3">
          <Button size="small" onClick={() => setStatus('completed')}>
            Mark completed
          </Button>
          <Button size="small" variant="secondary" onClick={() => setStatus('failed')}>
            Mark failed
          </Button>
        </div>
      </Alert>
      {status && (
        <SettleOrderModal order={order} status={status} onSettled={onSettled} onClose={() => setStatus(null)} />
      )}
    </>
  );
}
