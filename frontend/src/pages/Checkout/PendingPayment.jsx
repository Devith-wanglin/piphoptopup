import CopyButton from '../../components/CopyButton';
import Spinner from '../../components/Spinner';
import StatusPanel from '../../components/StatusPanel';
import useCountdown from '../../hooks/useCountdown';
import km from '../../locales/km';
import { formatCountdown, formatPrice } from '../../utils/format';
import NewOrderPrompt from './NewOrderPrompt';
import PaymentQr from './PaymentQr';

// Screen readers stay silent about the timer, so they get these warnings instead. The lowest number comes first.
const WARN_AT_MINUTES = [1, 5];

export default function PendingPayment({ order, onNewOrder }) {
  const millisecondsLeft = useCountdown(order.localExpiresAt);
  const warningMinutes = WARN_AT_MINUTES.find((minutes) => millisecondsLeft <= minutes * 60 * 1000);

  if (millisecondsLeft === 0) {
    return <StatusPanel tone="progress" title={km.payment.timeOver} />;
  }

  return (
    <div className="space-y-4">
      <div className="text-center">
        <h2 className="text-lg font-bold">{km.payment.scan}</h2>
        <p className="text-xl font-bold text-indigo-700">{formatPrice(order.amount_usd, order.amount_khr)}</p>
      </div>
      <PaymentQr payment={order.payment} />
      <p className="text-center">
        {km.payment.timeLeft}{' '}
        <strong role="timer" className={`tabular-nums ${warningMinutes ? 'text-red-700' : ''}`}>
          {formatCountdown(millisecondsLeft)}
        </strong>
      </p>
      <p role="status" className="sr-only">
        {warningMinutes && km.payment.almostOver(warningMinutes)}
      </p>
      <ol className="list-decimal space-y-1 pl-6 text-sm text-slate-700">
        {km.payment.instructions.map((instruction) => (
          <li key={instruction}>{instruction}</li>
        ))}
      </ol>
      <p className="text-sm text-slate-600">{km.payment.samePhone}</p>
      <CopyButton
        text={order.payment.qr_string}
        label={km.payment.copyText}
        failedHint={km.payment.copyTextFailed}
      />
      <div className="space-y-1 rounded-xl bg-indigo-50 p-3 text-sm text-indigo-900">
        <p role="status" className="flex items-center gap-2 font-semibold">
          <Spinner /> {km.payment.waiting}
        </p>
        <p>{km.payment.payOnce}</p>
      </div>
      <details className="text-sm">
        <summary className="cursor-pointer py-1 text-slate-600">{km.payment.wrongOrder}</summary>
        <div className="pt-2">
          <NewOrderPrompt onConfirm={onNewOrder} />
        </div>
      </details>
    </div>
  );
}
