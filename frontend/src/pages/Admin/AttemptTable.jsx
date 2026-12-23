import Table from '../../components/Table';
import { formatStatus, formatUsd, formatKhTime } from '../../utils/format';

const COLUMNS = ['ID', 'Status', 'Method', 'Cost', 'Reference', 'Error', 'Time (KH time)'];

export default function AttemptTable({ attempts }) {
  return (
    <Table label="Delivery attempts" columns={COLUMNS}>
      {attempts.map((attempt) => (
        <tr key={attempt.id} className="align-top">
          <td className="px-4 py-3">{attempt.id}</td>
          <td className="px-4 py-3 font-medium">{formatStatus(attempt.status)}</td>
          <td className="whitespace-nowrap px-4 py-3">{formatStatus(attempt.method)}</td>
          <td className="px-4 py-3">{attempt.cost_usd && formatUsd(attempt.cost_usd)}</td>
          <td className="px-4 py-3">{attempt.supplier_ref}</td>
          <td className="min-w-56 px-4 py-3">{attempt.error_message}</td>
          <td className="whitespace-nowrap px-4 py-3">{formatKhTime(attempt.created_at)}</td>
        </tr>
      ))}
    </Table>
  );
}
