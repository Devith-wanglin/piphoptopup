import DetailList from '../../components/DetailList';
import { formatPrice } from '../../utils/format';
import { formatPlayer } from '../../utils/playerId';

export default function OrderSummary({ order }) {
  return (
    <div className="space-y-2">
      <h3 className="font-bold">Order summary</h3>
      <DetailList
        rows={[
          ['Order number', order.order_number],
          ['Game', order.gameName],
          ['Package', order.package_name],
          ['Player', formatPlayer({ name: order.player_name, playerId: order.player_id, zoneId: order.zone_id })],
          ['Amount', formatPrice(order.amount_usd, order.amount_khr)],
          ['Delivery reference', order.supplier_ref],
        ]}
      />
    </div>
  );
}
