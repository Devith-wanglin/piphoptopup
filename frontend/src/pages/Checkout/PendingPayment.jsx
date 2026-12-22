import Spinner from '../../components/Spinner';
import StatusPanel from '../../components/StatusPanel';
import useCountdown from '../../hooks/useCountdown';
import { formatCountdown, formatPrice } from '../../utils/format';
import NewOrderPrompt from './NewOrderPrompt';
import PaymentQr from './PaymentQr';

export default function PendingPayment({ order, onNewOrder }) {
  const millisecondsLeft = useCountdown(order.localExpiresAt);

  if (millisecondsLeft === 0) {
    return <StatusPanel tone="progress" title="The payment time is over. Checking your order..." />;
  }

  return (
    <div className="space-y-4">
      <div className="text-center">
        <h2 className="text-lg font-bold">Scan to pay with KHQR</h2>
        <p className="text-xl font-bold text-indigo-700">{formatPrice(order.amount_usd, order.amount_khr)}</p>
      </div>
      <PaymentQr payment={order.payment} />
      <p className="text-center">
        This QR expires in{' '}
        <strong role="timer" className="tabular-nums">
          {formatCountdown(millisecondsLeft)}
        </strong>
      </p>
      <p className="text-center text-sm text-slate-600">
        Scan it with your bank app. Paying on this phone? Take a screenshot and open it in your bank app.
      </p>
      <div className="space-y-1 rounded-xl bg-indigo-50 p-3 text-sm text-indigo-900">
        <p role="status" className="flex items-center gap-2 font-semibold">
          <Spinner /> Waiting for your payment...
        </p>
        <p>Pay only once. This page updates by itself, up to a minute after you pay.</p>
      </div>
      <details className="text-sm">
        <summary className="cursor-pointer py-1 text-slate-600">Wrong package or player?</summary>
        <div className="pt-2">
          <NewOrderPrompt onConfirm={onNewOrder} />
        </div>
      </details>
    </div>
  );
}
