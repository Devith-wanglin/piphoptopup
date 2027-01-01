import { MessageCircleIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import km from '../../locales/km';
import { formatPrice } from '../../utils/format';

const DEFAULT_SUPPORT_URL = 'https://t.me/devith_virgo';

/**
 * The button to the support, on every step. With an `order`, Telegram opens with a message that already has its number
 * and amount.
 */
export default function SupportNote({ order, hasRefundPolicy = false }) {
  let url = import.meta.env.VITE_SUPPORT_URL || DEFAULT_SUPPORT_URL;

  if (order) {
    const message = km.support.message(order.order_number, formatPrice(order.amount_usd, order.amount_khr));

    // Not URLSearchParams: it writes a space as "+", and Telegram shows that plus.
    url += `?text=${encodeURIComponent(message)}`;
  }

  return (
    <div className="flex flex-col gap-3 text-sm text-muted-foreground">
      {hasRefundPolicy ? (
        <p className="text-foreground">{km.support.refundPolicy}</p>
      ) : (
        <p>
          {km.support.needHelp} {order && km.support.sendNumber}
        </p>
      )}
      <Button asChild variant="outline" size="lg" className="text-foreground">
        <a href={url} target="_blank" rel="noreferrer">
          <MessageCircleIcon aria-hidden="true" />
          {km.support.contact}
        </a>
      </Button>
    </div>
  );
}
