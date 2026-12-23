import Button from '../../components/Button';
import StatusPanel from '../../components/StatusPanel';
import GiftCardPin from './GiftCardPin';
import NewOrderPrompt from './NewOrderPrompt';
import PendingPayment from './PendingPayment';

/**
 * Tells the customer what happens with the order. Every state in which a payment may already exist
 * says not to pay again.
 */
export default function OrderStatus({ order, isMissing, isPolling, onNewOrder }) {
  if (isMissing) {
    return (
      <StatusPanel tone="warning" title="We could not find this order">
        <NewOrderPrompt onConfirm={onNewOrder} />
      </StatusPanel>
    );
  }

  switch (order.status) {
    case 'pending_payment':
      return <PendingPayment order={order} onNewOrder={onNewOrder} />;

    case 'paid':
    case 'processing':
      return isPolling ? (
        <StatusPanel tone="progress" title="Payment received. Delivering...">
          <p className="text-center text-slate-600">This usually takes a few seconds. Do not pay again.</p>
        </StatusPanel>
      ) : (
        <StatusPanel tone="warning" title="Delivery takes longer than usual">
          <p className="text-center text-slate-600">
            We received your payment. Please wait or contact support. Do NOT create a new order or pay again.
          </p>
        </StatusPanel>
      );

    case 'completed':
      return order.game === 'roblox' ? (
        <StatusPanel tone="success" title="Your gift card is ready">
          <GiftCardPin order={order} onNewOrder={onNewOrder} />
        </StatusPanel>
      ) : (
        <StatusPanel tone="success" title="Top-up complete">
          <p className="text-center text-slate-600">
            We sent {order.package_name} to {order.player_name}.
          </p>
          <Button onClick={onNewOrder}>Top up again</Button>
        </StatusPanel>
      );

    case 'manual_review':
      return (
        <StatusPanel tone="warning" title="We are reviewing your order">
          <p className="text-center text-slate-600">
            We received your payment and are reviewing it manually. Please wait.{' '}
            <strong>Do NOT create a new order or pay again.</strong>
          </p>
        </StatusPanel>
      );

    case 'failed': {
      const isExpired = order.failure_reason === 'payment_expired';

      return (
        <StatusPanel
          tone="warning"
          title={isExpired ? 'This payment QR has expired' : 'This order could not be completed'}
        >
          <p className="text-center text-slate-600">
            {isExpired ? 'We did not receive a payment in time. Do not use this QR any more.' : 'Please contact support.'}
            {isExpired && isPolling && ' We are still checking for a late payment.'}
          </p>
          <NewOrderPrompt onConfirm={onNewOrder} />
        </StatusPanel>
      );
    }

    default:
      return isPolling ? (
        <StatusPanel tone="progress" title="Checking your order..." />
      ) : (
        <StatusPanel tone="warning" title="We could not check your order" />
      );
  }
}
