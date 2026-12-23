import CopyButton from '../../components/CopyButton';
import DetailList from '../../components/DetailList';
import km from '../../locales/km';
import { formatPrice } from '../../utils/format';
import { formatPlayer } from '../../utils/playerId';
import { translate } from '../../utils/translate';

export default function OrderSummary({ order }) {
  const orderNumber = (
    <div className="flex flex-wrap items-baseline justify-end gap-x-3 gap-y-1">
      <span className="select-all">{order.order_number}</span>
      <CopyButton
        className="flex flex-col items-end"
        text={order.order_number}
        label={
          <span>
            {km.copy.copy} <span className="sr-only">{km.fields.orderNumber}</span>
          </span>
        }
      />
    </div>
  );

  return (
    <div className="space-y-2">
      <h3 className="font-bold">{km.order.summary}</h3>
      <DetailList
        rows={[
          [km.fields.orderNumber, orderNumber],
          [km.fields.game, order.gameName],
          [km.fields.package, translate(order.package_name)],
          [km.fields.player, formatPlayer({ name: order.player_name, playerId: order.player_id, zoneId: order.zone_id })],
          [km.fields.amount, formatPrice(order.amount_usd, order.amount_khr)],
          [km.fields.reference, order.supplier_ref],
        ]}
      />
    </div>
  );
}
