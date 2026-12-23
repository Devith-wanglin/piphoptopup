import Button from '../../components/Button';
import StatusPanel from '../../components/StatusPanel';
import km from '../../locales/km';
import { translate } from '../../utils/translate';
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
      <StatusPanel tone="warning" title={km.order.missing}>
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
        <StatusPanel tone="progress" title={km.order.paid}>
          <p className="text-center text-slate-600">{km.order.paidText}</p>
        </StatusPanel>
      ) : (
        <StatusPanel tone="warning" title={km.order.delayed}>
          <p className="text-center text-slate-600">
            {km.order.delayedText} <strong>{km.order.dontOrderAgain}</strong>
          </p>
        </StatusPanel>
      );

    case 'completed':
      return order.game === 'roblox' ? (
        <StatusPanel tone="success" title={km.order.giftCardReady}>
          <GiftCardPin order={order} onNewOrder={onNewOrder} />
        </StatusPanel>
      ) : (
        <StatusPanel tone="success" title={km.order.completed}>
          <p className="text-center text-slate-600">
            {km.order.completedText(translate(order.package_name), order.player_name)}
          </p>
          <Button onClick={onNewOrder}>{km.newOrder.buyAgain}</Button>
        </StatusPanel>
      );

    case 'manual_review':
      return (
        <StatusPanel tone="warning" title={km.order.review}>
          <p className="text-center text-slate-600">
            {km.order.reviewText} <strong>{km.order.dontOrderAgain}</strong>
          </p>
        </StatusPanel>
      );

    case 'failed': {
      const isExpired = order.failure_reason === 'payment_expired';

      return (
        <StatusPanel
          tone="warning"
          title={isExpired ? km.order.expired : km.order.failed}
        >
          <p className="text-center text-slate-600">
            {isExpired ? km.order.expiredText : km.order.failedText} {isExpired && isPolling && km.order.lateCheck}
          </p>
          <NewOrderPrompt onConfirm={onNewOrder} />
        </StatusPanel>
      );
    }

    default:
      return isPolling ? (
        <StatusPanel tone="progress" title={km.order.checking} />
      ) : (
        <StatusPanel tone="warning" title={km.order.checkFailed} />
      );
  }
}
