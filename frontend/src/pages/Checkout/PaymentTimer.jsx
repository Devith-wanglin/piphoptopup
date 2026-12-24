import { ClockIcon } from 'lucide-react';
import km from '../../locales/km';
import { formatCountdown } from '../../utils/format';

/**
 * The time left to pay, as a number and as a bar that gets shorter.
 */
export default function PaymentTimer({ millisecondsLeft, totalMilliseconds, isAlmostOver }) {
  return (
    <div className={`space-y-2 text-sm ${isAlmostOver ? 'text-destructive' : 'text-foreground'}`}>
      <p className="flex items-center justify-center gap-2">
        <ClockIcon aria-hidden="true" className="size-4" />
        {km.payment.timeLeft}
        <strong role="timer" className="text-lg tabular-nums">
          {formatCountdown(millisecondsLeft)}
        </strong>
      </p>
      <svg
        aria-hidden="true"
        viewBox="0 0 100 4"
        preserveAspectRatio="none"
        className="h-1.5 w-full rounded-full bg-white/10"
      >
        <rect
          width={Math.min(100, (100 * millisecondsLeft) / totalMilliseconds)}
          height="4"
          className={isAlmostOver ? 'fill-destructive' : 'fill-ring'}
        />
      </svg>
    </div>
  );
}
