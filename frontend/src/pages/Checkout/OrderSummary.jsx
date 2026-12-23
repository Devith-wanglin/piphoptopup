import DetailList from '../../components/DetailList';
import km from '../../locales/km';
import { formatPrice } from '../../utils/format';
import { formatPlayer } from '../../utils/playerId';
import { translate } from '../../utils/translate';

export default function OrderSummary({ order }) {
  return (
    <div className="space-y-2">
      <h3 className="font-bold">{km.order.summary}</h3>
      <DetailList
        rows={[
          [km.fields.orderNumber, order.order_number],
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
