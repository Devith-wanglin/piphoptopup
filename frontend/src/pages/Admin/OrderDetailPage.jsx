import { useCallback, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { getOrder } from '../../api/admin/orders';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import DetailList from '../../components/DetailList';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import { formatKhTime, formatPrice, formatStatus, formatUsd } from '../../utils/format';
import { getGameName } from '../../utils/games';
<<<<<<< HEAD
import PaymentMismatch from './PaymentMismatch';
=======
import AttemptTable from './AttemptTable';
>>>>>>> origin/main
import ReviewActions from './ReviewActions';
import StatusBadge from './StatusBadge';
import TransactionTable from './TransactionTable';

export default function OrderDetailPage() {
  const { id } = useParams();
  const { state } = useLocation();
  const load = useCallback(() => getOrder(id), [id]);
  const { data: order, error, isLoading, reload } = useFetch(load);
  const [message, setMessage] = useState(null);

  const showResult = (text) => {
    setMessage(text);
    reload();
  };

  return (
    <>
      <Link
        to={`/admin/orders${state?.query ? `?${state.query}` : ''}`}
        className="inline-block text-sm font-semibold text-indigo-700 hover:underline"
      >
        Back to orders
      </Link>
      {message && <Alert tone="success">{message}</Alert>}
      {order ? (
        <>
          <div className="flex flex-wrap items-center gap-3">
            <h1 className="text-2xl font-bold">{order.order_number}</h1>
            <StatusBadge status={order.status} />
            <div className="ml-auto">
              <Button size="small" variant="secondary" onClick={reload}>
                Refresh
              </Button>
            </div>
          </div>
          {order.status === 'manual_review' && (
            <ReviewActions order={order} onSettled={(status) => showResult(`The order is now ${status}.`)} />
          )}
          {order.payment_mismatch_notes && (
            <PaymentMismatch order={order} onResolved={() => showResult('The payment problem is settled.')} />
          )}
          <div className="grid items-start gap-4 md:grid-cols-2">
            <Card>
              <h2 className="font-bold">Order</h2>
              <DetailList
                rows={[
                  ['Game', getGameName(order.game)],
                  ['Package', order.package_name],
                  ['Player name', order.player_name],
                  ['User ID', order.player_id],
                  ['Zone ID', order.zone_id],
                  ['Age 16+ confirmed', order.age_verified && 'Yes'],
                  ['Delivery method', order.fulfillment_method && formatStatus(order.fulfillment_method)],
                  ['Supplier', order.fulfillment_supplier],
                  ['Supplier reference', order.fulfillment_ref ?? order.supplier_ref],
                  ['PIN', order.pin && `${order.pin.masked_code} (${order.pin.status})`],
                  ['Reason', order.failure_reason && formatStatus(order.failure_reason)],
                ]}
              />
            </Card>
            <Card>
              <h2 className="font-bold">Money and time</h2>
              <DetailList
                rows={[
                  ['Amount', formatPrice(order.amount_usd, order.amount_khr)],
                  ['Cost', formatUsd(order.cost_usd)],
                  [order.status === 'completed' ? 'Profit' : 'Profit if completed', formatUsd(order.profit_usd)],
                  ['Created (KH time)', formatKhTime(order.created_at)],
                  ['Expires (KH time)', formatKhTime(order.expires_at)],
                  ['Paid (KH time)', formatKhTime(order.paid_at)],
                  ['Completed (KH time)', formatKhTime(order.completed_at)],
                ]}
              />
            </Card>
          </div>
          {order.fulfillment_attempts.length > 0 && (
            <>
              <h2 className="font-bold">Delivery attempts</h2>
              <AttemptTable attempts={order.fulfillment_attempts} />
            </>
          )}
          <h2 className="font-bold">Payments</h2>
          {order.transactions.length === 0 ? (
            <p className="text-slate-600">No payment was received for this order.</p>
          ) : (
            <TransactionTable transactions={order.transactions} />
          )}
        </>
      ) : (
        <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />
      )}
    </>
  );
}
