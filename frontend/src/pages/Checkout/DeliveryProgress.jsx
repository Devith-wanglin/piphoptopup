import { CheckIcon, CircleIcon } from 'lucide-react';
import { Spinner } from '@/components/ui/spinner';
import km from '../../locales/km';
import { translate } from '../../utils/translate';

/**
 * The way of a paid order that is not delivered yet. So the first step is always done and the last one always next.
 */
export default function DeliveryProgress({ order, hasCode }) {
  return (
    <ol aria-label={km.order.progress} className="mx-auto w-fit space-y-2 text-sm">
      <li className="flex items-center gap-3 text-muted-foreground">
        <CheckIcon aria-hidden="true" className="size-4 shrink-0 text-success" />
        <span>
          {km.order.received} <span className="sr-only">{km.checkout.stepDone}</span>
        </span>
      </li>
      <li aria-current="step" className="flex items-center gap-3 font-semibold">
        <Spinner aria-hidden="true" className="shrink-0 text-ring" />
        <span className="min-w-0 break-words">
          {hasCode ? km.order.preparingCode : km.order.sendingTo(order.player_name)}
        </span>
      </li>
      <li className="flex items-center gap-3 text-muted-foreground">
        <CircleIcon aria-hidden="true" className="size-4 shrink-0" />
        <span className="min-w-0 break-words">{km.order.willReceive(translate(order.package_name))}</span>
      </li>
    </ol>
  );
}
