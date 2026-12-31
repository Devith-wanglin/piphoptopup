import { ReceiptTextIcon } from 'lucide-react';
import CopyButton from '../../components/CopyButton';
import km from '../../locales/km';
import { formatPrice } from '../../utils/format';
import { formatPlayer } from '../../utils/playerId';
import { translate } from '../../utils/translate';

/**
 * What was ordered, in the look of a paper receipt. Once the order is completed, the customer can copy all of it.
 */
export default function OrderSummary({ order }) {
  const isCompleted = order.status === 'completed';
  const rows = [
    [km.fields.game, order.gameName],
    [km.fields.package, translate(order.package_name)],
    [km.fields.player, formatPlayer({ name: order.player_name, playerId: order.player_id, zoneId: order.zone_id })],
    [km.fields.amount, formatPrice(order.amount_usd, order.amount_khr)],
    ['Gamepass', order.gamepass && `${order.gamepass.id} (${order.gamepass.price_robux.toLocaleString('en-US')} Robux)`],
    [km.fields.reference, order.supplier_ref],
  ].filter(([, value]) => value);

  const receipt = [[km.fields.orderNumber, order.order_number], ...rows]
    .map(([label, value]) => km.order.receiptLine(label, value))
    .join('\n');

  return (
    <div
      className={`overflow-hidden rounded-2xl border text-sm ${isCompleted ? 'border-success/40 bg-success/[0.07]' : 'border-white/10 bg-white/[0.04]'}`}
    >
      <h3 className="flex items-center gap-2 px-4 pt-4 font-semibold">
        <ReceiptTextIcon aria-hidden="true" className="size-5 text-accent-foreground" />
        {km.order.summary}
      </h3>
      <dl>
        {/* The dashed line and the two round cuts (`before:` and `after:`) make it look like a torn-off receipt. */}
        <div className="relative mb-2 grid grid-cols-[1fr_auto] items-center gap-x-4 border-b border-dashed border-white/20 px-4 py-3 before:absolute before:-bottom-2 before:-left-2 before:size-4 before:rounded-full before:border before:border-white/20 before:bg-card after:absolute after:-bottom-2 after:-right-2 after:size-4 after:rounded-full after:border after:border-white/20 after:bg-card">
          <dt className="text-muted-foreground">{km.fields.orderNumber}</dt>
          <dd className="col-start-1 select-all text-base font-semibold tabular-nums">{order.order_number}</dd>
          <dd className="col-start-2 row-span-2 row-start-1">
            <CopyButton
              text={order.order_number}
              label={
                <span>
                  {km.copy.copy} <span className="sr-only">{km.fields.orderNumber}</span>
                </span>
              }
            />
          </dd>
        </div>
        {rows.map(([label, value]) => (
          <div key={label} className="flex items-baseline justify-between gap-4 px-4 py-2 last:pb-4">
            <dt className="shrink-0 text-muted-foreground">{label}</dt>
            <dd className="min-w-0 break-words text-right font-medium tabular-nums">{value}</dd>
          </div>
        ))}
      </dl>
      {isCompleted && <CopyButton text={receipt} label={km.order.copyReceipt} className="px-4 pb-4" />}
    </div>
  );
}
