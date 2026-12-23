import { useState } from 'react';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import kmAdmin from '../../locales/kmAdmin';
import SettleOrderModal from './SettleOrderModal';

export default function ReviewActions({ order, onSettled }) {
  const [status, setStatus] = useState(null);

  return (
    <>
      <Alert tone="warning">
        <p className="font-semibold">{kmAdmin.review.reasons[order.failure_reason] ?? kmAdmin.review.otherReason}</p>
        <p>{order.game === 'roblox' ? kmAdmin.review.withPin : kmAdmin.review.byHand}</p>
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
