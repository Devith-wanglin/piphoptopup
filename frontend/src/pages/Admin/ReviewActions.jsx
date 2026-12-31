import { useState } from 'react';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import kmAdmin from '../../locales/kmAdmin';
import { isBoughtCardSku } from '../../utils/robux';
import SettleOrderModal from './SettleOrderModal';

const getAdvice = ({ delivery_type: deliveryType, primary_sku: sku, failure_reason: reason }) => {
  const isUnclear = reason === 'delivery_unclear';

  if (deliveryType !== 'pin_stock') {
    return isUnclear ? kmAdmin.review.byHandUnclear : kmAdmin.review.byHand;
  }
  if (isBoughtCardSku(sku)) {
    return kmAdmin.review.withSupplierPin;
  }

  return isUnclear ? kmAdmin.review.withPinUnclear : kmAdmin.review.withPin;
};

export default function ReviewActions({ order, onSettled }) {
  const [status, setStatus] = useState(null);

  return (
    <>
      <Alert tone="warning">
        <p className="font-semibold">{kmAdmin.review.reasons[order.failure_reason] ?? kmAdmin.review.otherReason}</p>
        <p>{getAdvice(order)}</p>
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
