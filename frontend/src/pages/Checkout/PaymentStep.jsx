import { TriangleAlertIcon } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import useOrderPolling from '../../hooks/useOrderPolling';
import km from '../../locales/km';
import { getErrorMessage } from '../../utils/errorMessages';
import OrderStatus from './OrderStatus';
import OrderSummary from './OrderSummary';
import SupportNote from './SupportNote';

/** The seller has not bought the gamepass of the customer yet. */
const NEEDS_GAMEPASS = ['pending_payment', 'paid', 'processing', 'manual_review'];

export default function PaymentStep({ initialOrder, onNewOrder, onRenewed }) {
  const { order, error, isPolling, checkAgain } = useOrderPolling(initialOrder);
  const isMissing = error?.code === 'ORDER_NOT_FOUND';
  // OrderStatus shows the support button itself, together with the refund policy.
  const hasRefundPolicy =
    !isMissing &&
    (order.status === 'manual_review' || (order.status === 'failed' && order.failure_reason !== 'payment_expired'));
  const canCheckAgain = !isPolling && !isMissing && order.status !== 'completed';

  return (
    <div className="flex flex-col gap-5">
      {error && !isMissing && (
        <Alert variant="warning">
          <TriangleAlertIcon aria-hidden="true" />
          <AlertDescription>
            {getErrorMessage(error)} {isPolling && km.payment.keepTrying} {km.payment.dontPayAgain}
          </AlertDescription>
        </Alert>
      )}
      <OrderStatus
        order={order}
        isMissing={isMissing}
        isPolling={isPolling}
        onNewOrder={onNewOrder}
        onRenewed={onRenewed}
      />
      {order.gamepass && NEEDS_GAMEPASS.includes(order.status) && (
        <Alert role="note" variant="warning">
          <TriangleAlertIcon aria-hidden="true" />
          <AlertDescription>{km.gamepass.keep(order.gamepass.price_robux.toLocaleString('en-US'))}</AlertDescription>
        </Alert>
      )}
      {canCheckAgain && (
        <Button variant="outline" size="lg" onClick={checkAgain}>
          {km.payment.checkAgain}
        </Button>
      )}
      <OrderSummary order={order} />
      {!hasRefundPolicy && <SupportNote order={order} />}
    </div>
  );
}
