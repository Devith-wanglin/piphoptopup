import { formatPrice } from '../../utils/format';

export default function OrderSummary({ order }) {
  const rows = [
    ['Order number', order.order_number],
    ['Game', order.gameName],
    ['Package', order.package_name],
    ['Player', `${order.player_name} - ${order.player_id} (${order.zone_id})`],
    ['Amount', formatPrice(order.amount_usd, order.amount_khr)],
    ['Delivery reference', order.supplier_ref],
  ].filter(([, value]) => value);

  return (
    <div>
      <h3 className="font-bold">Order summary</h3>
      <dl className="mt-2 divide-y divide-slate-100 text-sm">
        {rows.map(([label, value]) => (
          <div key={label} className="flex justify-between gap-4 py-2">
            <dt className="shrink-0 text-slate-500">{label}</dt>
            <dd className="min-w-0 break-words text-right font-medium">{value}</dd>
          </div>
        ))}
      </dl>
    </div>
  );
}
