import { Link } from 'react-router-dom';
import Table from '../../components/Table';
import kmAdmin from '../../locales/kmAdmin';
import { formatCode } from '../../utils/codes';
import { formatKhTime, formatUsd } from '../../utils/format';

const COLUMNS = [
  'ID',
  'PIN',
  kmAdmin.pins.value,
  kmAdmin.common.status,
  kmAdmin.nav.orders,
  kmAdmin.pins.usedAt,
  kmAdmin.pins.addedAt,
];

export default function PinTable({ pins }) {
  return (
    <Table label="PIN" columns={COLUMNS}>
      {pins.map((pin) => (
        <tr key={pin.id}>
          <td className="px-4 py-3">{pin.id}</td>
          <td className="px-4 py-3 font-mono">{pin.masked_code}</td>
          <td className="px-4 py-3">{pin.value_usd ? formatUsd(pin.value_usd) : 'Robux'}</td>
          <td className="px-4 py-3">{formatCode(pin.status)}</td>
          <td className="whitespace-nowrap px-4 py-3">
            {pin.order_id && (
              <Link to={`/admin/orders/${pin.order_id}`} className="font-semibold text-indigo-700 hover:underline">
                {pin.order_number}
              </Link>
            )}
          </td>
          <td className="whitespace-nowrap px-4 py-3 text-slate-600">{formatKhTime(pin.used_at)}</td>
          <td className="whitespace-nowrap px-4 py-3 text-slate-600">{formatKhTime(pin.created_at)}</td>
        </tr>
      ))}
    </Table>
  );
}
