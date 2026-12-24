import Table from '../../components/Table';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatCode } from '../../utils/codes';
import { formatKhTime } from '../../utils/format';

const COLUMNS = [
  'ID',
  kmAdmin.common.status,
  km.fields.amount,
  'Gateway',
  km.fields.reference,
  kmAdmin.order.receivedAt,
  'Payload',
];

export default function TransactionTable({ transactions }) {
  return (
    <Table label={kmAdmin.order.payments} columns={COLUMNS}>
      {transactions.map((transaction) => (
        <tr key={transaction.id} className="align-top">
          <td className="px-4 py-3">{transaction.id}</td>
          <td className="whitespace-nowrap px-4 py-3 font-medium">{formatCode(transaction.status)}</td>
          <td className="whitespace-nowrap px-4 py-3">
            {transaction.amount} {transaction.currency}
          </td>
          <td className="px-4 py-3">{transaction.gateway}</td>
          <td className="px-4 py-3">{transaction.external_ref}</td>
          <td className="whitespace-nowrap px-4 py-3">{formatKhTime(transaction.created_at)}</td>
          <td className="px-4 py-3">
            <details>
              <summary className="cursor-pointer font-semibold text-indigo-700">{kmAdmin.order.showPayload}</summary>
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
