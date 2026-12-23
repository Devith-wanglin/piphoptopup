import { useState } from 'react';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import SettleOrderModal from './SettleOrderModal';

const REASONS = {
  late_payment: 'The customer paid after the QR had expired.',
  amount_mismatch: 'The payment does not match the amount or the currency of the order.',
  supplier_failed: 'The customer paid, but the supplier could not deliver.',
  out_of_stock: 'The customer paid, but there was no PIN left.',
  unsupported_value: 'The customer paid, but the SKU of the package has no gift card value.',
};

export default function ReviewActions({ order, onSettled }) {
  const [status, setStatus] = useState(null);

  return (
    <>
      <Alert tone="warning">
        <p className="font-semibold">{REASONS[order.failure_reason] ?? 'This order needs a decision.'}</p>
        {order.game === 'roblox' ? (
          <p>
            Add codes for this value on the Roblox PINs page, then mark the order as completed. The customer gets a PIN
            from the stock. Or refund the customer and mark it as failed.
          </p>
        ) : (
          <p>
            Deliver the top-up by hand or refund the customer. Then record here what you did. The app does neither of
            them for you.
          </p>
        )}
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
