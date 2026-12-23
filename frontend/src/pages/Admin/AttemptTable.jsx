import Table from '../../components/Table';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatCode } from '../../utils/codes';
import { formatKhTime, formatUsd } from '../../utils/format';

const COLUMNS = [
  'ID',
  kmAdmin.common.status,
  kmAdmin.order.method,
  kmAdmin.common.cost,
  km.fields.reference,
  kmAdmin.order.attemptError,
  kmAdmin.order.attemptedAt,
];

export default function AttemptTable({ attempts }) {
  return (
    <Table label={kmAdmin.order.attempts} columns={COLUMNS}>
      {attempts.map((attempt) => (
        <tr key={attempt.id} className="align-top">
          <td className="px-4 py-3">{attempt.id}</td>
          <td className="px-4 py-3 font-medium">{formatCode(attempt.status)}</td>
          <td className="whitespace-nowrap px-4 py-3">{formatCode(attempt.method)}</td>
          <td className="px-4 py-3">{attempt.cost_usd && formatUsd(attempt.cost_usd)}</td>
          <td className="px-4 py-3">{attempt.supplier_ref}</td>
          <td className="min-w-56 px-4 py-3">{attempt.error_message}</td>
          <td className="whitespace-nowrap px-4 py-3">{formatKhTime(attempt.created_at)}</td>
        </tr>
      ))}
    </Table>
  );
}
