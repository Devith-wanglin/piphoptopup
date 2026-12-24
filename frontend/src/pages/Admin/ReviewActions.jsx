import { useState } from 'react';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import kmAdmin from '../../locales/kmAdmin';
import SettleOrderModal from './SettleOrderModal';

export default function ReviewActions({ order, onSettled }) {
  const [status, setStatus] = useState(null);
  const isUnclear = order.failure_reason === 'delivery_unclear';
  const byHand = isUnclear ? kmAdmin.review.byHandUnclear : kmAdmin.review.byHand;
  const withPin = isUnclear ? kmAdmin.review.withPinUnclear : kmAdmin.review.withPin;

  return (
    <>
      <Alert tone="warning">
        <p className="font-semibold">{kmAdmin.review.reasons[order.failure_reason] ?? kmAdmin.review.otherReason}</p>
        <p>{order.delivery_type === 'pin_stock' ? withPin : byHand}</p>
        <div className="flex flex-wrap gap-3">
          <Button size="small" onClick={() => setStatus('completed')}>
            {kmAdmin.review.markCompleted}
          </Button>
          <Button size="small" variant="secondary" onClick={() => setStatus('failed')}>
            {kmAdmin.review.markFailed}
          </Button>
        </div>
      </Alert>
      {status && (
        <SettleOrderModal order={order} status={status} onSettled={onSettled} onClose={() => setStatus(null)} />
      )}
    </>
  );
}
