import { ExternalLinkIcon, TriangleAlertIcon } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import CopyButton from '../../components/CopyButton';
import km from '../../locales/km';
import { translate } from '../../utils/translate';
import CheckboxCard from './CheckboxCard';
import CtaButton from './CtaButton';
import GameEmblem from './GameEmblem';

const REDEEM_URL = 'https://www.roblox.com/redeem';

/**
 * The gift card code of a completed Roblox order. A new order removes this one from the device, and the code with it.
 * So the customer has to confirm first that the code is saved.
 */
export default function GiftCardPin({ order, onNewOrder }) {
  const { delivered_pin: code, package_name: packageName } = order;
  const [isSaved, setIsSaved] = useState(false);

  // An admin has completed the order by hand, and sends the code in another way.
  if (!code) {
    return (
      <>
        <Alert variant="warning">
          <TriangleAlertIcon aria-hidden="true" />
          <AlertDescription>{km.giftCard.notHere}</AlertDescription>
        </Alert>
        <CtaButton onClick={onNewOrder}>{km.newOrder.buyAgain}</CtaButton>
      </>
    );
  }

  return (
    <div className="space-y-4">
      <div className="relative isolate animate-rise overflow-hidden rounded-2xl border border-white/20 bg-gradient-to-br from-red-700 via-red-950 to-slate-900 p-4 shadow-2xl shadow-red-950/60 sm:p-6">
        <GameEmblem slug="roblox" className="absolute -right-6 -top-6 -z-10 size-36 rotate-12 opacity-30" />
        <p className="text-sm">{km.giftCard.code(translate(packageName))}</p>
        <p
          data-testid="pin"
          className="my-4 select-all break-words rounded-xl border border-dashed border-white/40 bg-black/40 px-2 py-4 text-center font-mono text-lg font-bold sm:text-2xl sm:tracking-wider"
        >
          {code}
        </p>
        <CopyButton text={code} label={km.giftCard.copy} />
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
