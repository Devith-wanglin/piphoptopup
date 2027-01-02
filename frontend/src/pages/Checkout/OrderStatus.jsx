import StatusPanel from '../../components/StatusPanel';
import en from '../../locales/en';
import km from '../../locales/km';
import { INSTANT, isRobux } from '../../utils/robux';
import { translate } from '../../utils/translate';
import CtaButton from './CtaButton';
import DeliveryProgress from './DeliveryProgress';
import GiftCardPin from './GiftCardPin';
import NewOrderPrompt from './NewOrderPrompt';
import PendingPayment from './PendingPayment';
import SupportNote from './SupportNote';

/**
 * Tells the customer what happens with the order. Every state in which a payment may already exist
 * says not to pay again.
 */
export default function OrderStatus({ order, isMissing, isPolling, onNewOrder, onRenewed }) {
  if (isMissing) {
    return (
      <StatusPanel tone="warning" title={km.order.missing}>
        <NewOrderPrompt onConfirm={onNewOrder} />
      </StatusPanel>
    );
  }

  const hasRobux = isRobux(order.game, order.delivery_type);
  const hasCode = order.game === 'roblox' && !hasRobux;
  // An order from before there were routes has none, and is an Instant Transfer.
  const route = order.robux_route ?? INSTANT;
  const isSlow = hasRobux && route !== INSTANT;
  const instant = order.takes_minutes ? km.robux.pendingMinutes : km.robux.pending;
  const sending = isSlow ? km.robuxRoutes[route].sending : instant;
  const sent = isSlow ? km.robuxRoutes[route].wait : instant;

  switch (order.status) {
    case 'pending_payment':
      return <PendingPayment order={order} onNewOrder={onNewOrder} />;

    case 'paid':
    case 'processing':
      // Robux arrive within seconds after Roblox checks the account. While processing, do not call them late.
      return isPolling || hasRobux ? (
        <StatusPanel
          tone="progress"
          title={km.order.paid}
          english={isPolling && (hasCode ? en.preparingCode : (isSlow ? en.sendingSlowly : en.sending)(order.package_name))}
        >
          <DeliveryProgress order={order} hasCode={hasCode} />
          <p className="text-center text-muted-foreground">
            {hasRobux ? `${sending} ${km.order.dontOrderAgain}` : km.order.paidText}
          </p>
        </StatusPanel>
      ) : (
        <StatusPanel tone="warning" title={km.order.delayed}>
          <p className="text-center text-muted-foreground">
            {km.order.delayedText} <strong className="text-foreground">{km.order.dontOrderAgain}</strong>
          </p>
        </StatusPanel>
      );

    case 'completed':
      return hasCode ? (
        <StatusPanel tone="success" title={km.order.giftCardReady} english={en.delivered}>
          <GiftCardPin order={order} onNewOrder={onNewOrder} />
        </StatusPanel>
      ) : (
        <StatusPanel tone="success" title={km.order.completed} english={en.delivered}>
          <p className="text-center text-muted-foreground">
            {km.order.completedText(translate(order.package_name), order.player_name)} {hasRobux && sent}
          </p>
          <CtaButton onClick={onNewOrder}>{km.newOrder.buyAgain}</CtaButton>
        </StatusPanel>
      );

    case 'manual_review':
      return (
        <StatusPanel tone="warning" title={km.order.review}>
          <p className="text-center text-muted-foreground">
            {km.order.reviewText} <strong className="text-foreground">{km.order.dontOrderAgain}</strong>
          </p>
          <SupportNote order={order} hasRefundPolicy />
        </StatusPanel>
      );

    case 'failed': {
      const isExpired = order.failure_reason === 'payment_expired';

      return (
        <StatusPanel
          tone="warning"
          title={isExpired ? km.order.expired : km.order.failed}
        >
          <p className="text-center text-muted-foreground">
            {isExpired ? km.order.expiredText : km.order.failedText} {isExpired && isPolling && km.order.lateCheck}
          </p>
          {isExpired ? (
            <NewOrderPrompt request={order.request} onRenewed={onRenewed} onConfirm={onNewOrder} />
          ) : (
            // Only an admin can end an order like this, and only one with a payment. So "I have not paid" would be wrong.
            <>
              <SupportNote order={order} hasRefundPolicy />
              <NewOrderPrompt
                warning={km.newOrder.needsNewPayment}
                confirmation={km.newOrder.numberSaved}
                onConfirm={onNewOrder}
              />
            </>
          )}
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
