import { Link, useNavigate } from 'react-router-dom';
import Table from '../../components/Table';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime, formatPrice, formatUsd } from '../../utils/format';
import { getGameName } from '../../utils/games';
import { formatPlayerId } from '../../utils/playerId';
import StatusBadge from './StatusBadge';

const COLUMNS = [
  km.fields.orderNumber,
  kmAdmin.common.status,
  km.fields.package,
  km.fields.player,
  km.fields.amount,
  kmAdmin.common.profit,
  kmAdmin.order.createdAt,
];

export default function OrderTable({ orders, query }) {
  const navigate = useNavigate();
  const state = { query };

  return (
    <Table label={kmAdmin.nav.orders} columns={COLUMNS}>
      {orders.map((order) => (
        <tr
          key={order.id}
          onClick={() => navigate(`/admin/orders/${order.id}`, { state })}
          className="cursor-pointer hover:bg-slate-50"
        >
          <td className="whitespace-nowrap px-4 py-3">
            {/* The row reacts to a mouse. The link is for the keyboard, screen readers and new tabs. */}
            <Link
              to={`/admin/orders/${order.id}`}
              state={state}
              onClick={(event) => event.stopPropagation()}
              className="font-semibold text-indigo-700 hover:underline"
            >
              {order.order_number}
            </Link>
          </td>
          <td className="px-4 py-3">
            <StatusBadge status={order.status} />
            {order.payment_mismatch_flag && (
              <span className="mt-1 block whitespace-nowrap text-xs font-semibold text-red-700">
                {kmAdmin.mismatch.label}
              </span>
            )}
          </td>
          <td className="px-4 py-3">
            <span className="block">{order.package_name}</span>
            <span className="text-slate-600">{getGameName(order.game)}</span>
          </td>
          <td className="px-4 py-3">
            <span className="block font-medium">{order.player_name}</span>
            <span className="text-slate-600">{formatPlayerId(order.player_id, order.zone_id)}</span>
          </td>
          <td className="whitespace-nowrap px-4 py-3">{formatPrice(order.amount_usd, order.amount_khr)}</td>
          <td
            className={`px-4 py-3 ${order.status === 'completed' ? 'font-semibold text-emerald-700' : 'text-slate-500'}`}
          >
            {formatUsd(order.profit_usd)}
          </td>
          <td className="whitespace-nowrap px-4 py-3 text-slate-600">{formatKhTime(order.created_at)}</td>
        </tr>
      ))}
    </Table>
  );
}
