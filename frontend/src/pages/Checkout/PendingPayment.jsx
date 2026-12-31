import { ChevronDownIcon, SmartphoneIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import CopyButton from '../../components/CopyButton';
import StatusPanel from '../../components/StatusPanel';
import useCountdown from '../../hooks/useCountdown';
import en from '../../locales/en';
import km from '../../locales/km';
import { isAbaPay } from '../../utils/paymentMethods';
import NewOrderPrompt from './NewOrderPrompt';
import PaymentQr from './PaymentQr';
import PaymentTimer from './PaymentTimer';
import SaveQrButton from './SaveQrButton';

// Screen readers stay silent about the timer, so they get these warnings instead. The lowest number comes first.
const WARN_AT_MINUTES = [1, 5];

export default function PendingPayment({ order, onNewOrder }) {
  const isAba = isAbaPay(order);
  const abaLink = isAba && order.payment.deeplink_url;
  const abaSamePhone = abaLink ? km.abaPay.samePhoneWithApp : km.abaPay.samePhone;
  const samePhone = isAba ? abaSamePhone : km.payment.samePhone;
  const millisecondsLeft = useCountdown(order.localExpiresAt);
  const totalMilliseconds = Date.parse(order.payment.expires_at) - Date.parse(order.created_at);
  // The QR of some gateways only lives 3 minutes. "Less than 5 minutes" would then be there from the start.
  const warningMinutes = WARN_AT_MINUTES.find(
    (minutes) => millisecondsLeft <= minutes * 60 * 1000 && minutes * 60 * 1000 < totalMilliseconds,
  );

  if (millisecondsLeft === 0) {
    return <StatusPanel tone="progress" title={km.payment.timeOver} />;
  }

  return (
    <div className="space-y-5">
      <div className="space-y-1 text-center">
        <h2 className="text-lg font-bold">{isAba ? km.abaPay.scan : km.payment.scan}</h2>
        <p lang="en" className="text-sm text-muted-foreground">
          {isAba ? en.waitingForAba : en.waiting}
        </p>
      </div>
      <div className="grid gap-5 md:grid-cols-2 md:gap-6">
        {/* On a phone the KHQR and the button below it fit on the first screen together. */}
        <div className="mx-auto w-full max-w-[16rem] space-y-3 md:max-w-[19rem]">
          <PaymentQr order={order} />
          {abaLink && (
            <Button asChild variant="cta" size="lg" className="w-full px-4">
              <a href={abaLink}>
                <SmartphoneIcon aria-hidden="true" />
                {km.abaPay.openApp}
              </a>
            </Button>
          )}
          <SaveQrButton order={order} variant={abaLink ? 'outline' : 'cta'} />
          <PaymentTimer
            millisecondsLeft={millisecondsLeft}
            totalMilliseconds={totalMilliseconds}
            isAlmostOver={Boolean(warningMinutes)}
          />
          <p role="status" className="sr-only">
            {warningMinutes && km.payment.almostOver(warningMinutes)}
          </p>
        </div>
        <div className="flex flex-col gap-4 text-sm">
          <section className="space-y-3">
            <h3 className="text-base font-semibold">{km.payment.onThisPhone}</h3>
            <ol className="space-y-3">
              {samePhone.map((instruction, index) => (
                <li key={instruction} className="flex gap-3">
                  <span
                    aria-hidden="true"
                    className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/20 text-xs font-bold text-accent-foreground"
                  >
                    {index + 1}
                  </span>
                  {instruction}
                </li>
              ))}
            </ol>
          </section>
          {/* On a computer nobody pays on the same device, so this comes first there. */}
          <section className="space-y-1 md:order-first">
            <h3 className="text-base font-semibold">{km.payment.onOtherPhone}</h3>
            <p>{isAba ? km.abaPay.otherPhone : km.payment.otherPhone}</p>
          </section>
          <CopyButton
            text={order.payment.qr_string}
            label={km.payment.copyText}
            failedHint={km.payment.copyTextFailed}
          />
          <div className="space-y-1 rounded-xl border border-ring/30 bg-primary/10 p-3">
            <p role="status" className="flex gap-2 font-semibold text-accent-foreground">
              <Spinner aria-hidden="true" className="mt-1 shrink-0" /> {km.payment.waiting}
            </p>
            <p>{km.payment.payOnce}</p>
          </div>
        </div>
      </div>
      <details className="group/details text-sm">
        <summary className="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded-lg text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring [&::-webkit-details-marker]:hidden">
          {km.payment.wrongOrder}
          <ChevronDownIcon aria-hidden="true" className="size-4 transition-transform group-open/details:rotate-180" />
        </summary>
        <NewOrderPrompt onConfirm={onNewOrder} />
      </details>
    </div>
  );
}
