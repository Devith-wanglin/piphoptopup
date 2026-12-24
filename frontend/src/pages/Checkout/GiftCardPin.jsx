import { ExternalLinkIcon } from 'lucide-react';
import { useCallback, useState } from 'react';
import { Skeleton } from '@/components/ui/skeleton';
import { showPin } from '../../api/orders';
import CopyButton from '../../components/CopyButton';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import CheckboxCard from './CheckboxCard';
import CtaButton from './CtaButton';
import ErrorAlert from './ErrorAlert';
import GameEmblem from './GameEmblem';

const REDEEM_URL = 'https://www.roblox.com/redeem';

/**
 * The gift card code of a completed Roblox order. A new order removes this one from the device, and the code with it.
 * So the customer has to confirm first that the code is saved.
 */
export default function GiftCardPin({ order, onNewOrder }) {
  const { order_number: orderNumber, public_token: publicToken } = order;
  const load = useCallback(() => showPin(orderNumber, publicToken), [orderNumber, publicToken]);
  const { data: pin, error, reload } = useFetch(load);
  const [isSaved, setIsSaved] = useState(false);

  if (error) {
    return <ErrorAlert error={error} onRetry={reload} />;
  }
  if (!pin) {
    return (
      <div role="status">
        <span className="sr-only">{km.common.loading}</span>
        <Skeleton className="h-48 rounded-2xl" />
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <div className="relative isolate animate-rise overflow-hidden rounded-2xl border border-white/20 bg-gradient-to-br from-red-700 via-red-950 to-slate-900 p-4 shadow-2xl shadow-red-950/60 sm:p-6">
        <GameEmblem slug="roblox" className="absolute -right-6 -top-6 -z-10 size-36 rotate-12 opacity-30" />
        <p className="text-sm">{km.giftCard.code(Number(pin.value_usd))}</p>
        <p
          data-testid="pin"
          className="my-4 select-all break-words rounded-xl border border-dashed border-white/40 bg-black/40 px-2 py-4 text-center font-mono text-lg font-bold sm:text-2xl sm:tracking-wider"
        >
          {pin.code}
        </p>
        <CopyButton text={pin.code} label={km.giftCard.copy} />
      </div>
      <p className="text-sm text-muted-foreground">
        {km.giftCard.redeem}{' '}
        <a
          href={REDEEM_URL}
          target="_blank"
          rel="noreferrer"
          className="inline-flex items-center gap-1 rounded-sm font-semibold text-accent-foreground underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        >
          roblox.com/redeem
          <ExternalLinkIcon aria-hidden="true" className="size-3.5" />
        </a>
        ។ {km.giftCard.secret}
      </p>
      <CheckboxCard checked={isSaved} onCheckedChange={setIsSaved}>
        {km.giftCard.saved}
      </CheckboxCard>
      <CtaButton disabled={!isSaved} onClick={onNewOrder}>
        {km.newOrder.buyAgain}
      </CtaButton>
    </div>
  );
}
