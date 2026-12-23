import Table from '../../components/Table';
import { formatKhTime, formatStatus } from '../../utils/format';

const COLUMNS = ['ID', 'Status', 'Amount', 'Gateway', 'Reference', 'Received (KH time)', 'Payload'];

export default function TransactionTable({ transactions }) {
  return (
    <Table label="Payments" columns={COLUMNS}>
      {transactions.map((transaction) => (
        <tr key={transaction.id} className="align-top">
          <td className="px-4 py-3">{transaction.id}</td>
          <td className="whitespace-nowrap px-4 py-3 font-medium">{formatStatus(transaction.status)}</td>
          <td className="whitespace-nowrap px-4 py-3">
            {transaction.amount} {transaction.currency}
          </td>
          <td className="px-4 py-3">{transaction.gateway}</td>
          <td className="px-4 py-3">{transaction.external_ref}</td>
          <td className="whitespace-nowrap px-4 py-3">{formatKhTime(transaction.created_at)}</td>
          <td className="px-4 py-3">
            <details>
              <summary className="cursor-pointer font-semibold text-indigo-700">Show</summary>
              <pre className="mt-2 min-w-72 max-w-md whitespace-pre-wrap break-all rounded-lg bg-slate-50 p-3 text-xs">
                {JSON.stringify(transaction.raw_payload, null, 2)}
              </pre>
            </details>
          </td>
        </tr>
      ))}
    </Table>
  );
}
