import { useCallback, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { getOrder } from '../../api/admin/orders';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import DetailList from '../../components/DetailList';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatCode } from '../../utils/codes';
import { formatKhTime, formatPrice, formatUsd } from '../../utils/format';
import { getGameName } from '../../utils/games';
import { getSupplierName } from '../../utils/suppliers';
import AttemptTable from './AttemptTable';
import PaymentMismatch from './PaymentMismatch';
import RefundReminder from './RefundReminder';
import ReviewActions from './ReviewActions';
import StatusBadge from './StatusBadge';
import SupplierRoutingPanel from './SupplierRoutingPanel';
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
        {kmAdmin.order.back}
      </Link>
      {message && <Alert tone="success">{message}</Alert>}
      {order ? (
        <>
          <div className="flex flex-wrap items-center gap-3">
            <h1 className="text-2xl font-bold">{order.order_number}</h1>
            <StatusBadge status={order.status} />
            <div className="ml-auto">
              <Button size="small" variant="secondary" onClick={reload}>
                {kmAdmin.common.refresh}
              </Button>
            </div>
          </div>
          <RefundReminder />
          {order.status === 'manual_review' && (
            <ReviewActions
              order={order}
              onSettled={(status) => showResult(kmAdmin.order.changed(formatCode(status)))}
            />
          )}
          {order.payment_mismatch_notes && (
            <PaymentMismatch order={order} onResolved={() => showResult(kmAdmin.mismatch.settled)} />
          )}
          {['processing', 'manual_review'].includes(order.status) && (
            <SupplierRoutingPanel orderId={order.id} onChanged={showResult} />
          )}
          <div className="grid items-start gap-4 md:grid-cols-2">
            <Card>
              <h2 className="font-bold">{km.order.summary}</h2>
              <DetailList
                rows={[
                  [km.fields.game, getGameName(order.game)],
                  [km.fields.package, order.package_name],
                  [kmAdmin.order.playerName, order.player_name],
                  [km.fields.userId, order.player_id],
                  [km.fields.zoneId, order.zone_id],
                  [kmAdmin.order.age, order.age_verified && kmAdmin.order.ageConfirmed],
                  [kmAdmin.order.method, order.fulfillment_method && formatCode(order.fulfillment_method)],
                  [kmAdmin.order.supplier, getSupplierName(order.fulfillment_supplier)],
                  [kmAdmin.order.supplierReference, order.fulfillment_ref ?? order.supplier_ref ?? order.fulfillment_request_ref],
                  ['PIN', order.pin && `${order.pin.masked_code} (${formatCode(order.pin.status)})`],
                  [kmAdmin.order.reason, order.failure_reason && formatCode(order.failure_reason)],
                ]}
              />
            </Card>
            <Card>
              <h2 className="font-bold">{kmAdmin.order.moneyAndTime}</h2>
              <DetailList
                rows={[
                  [km.fields.amount, formatPrice(order.amount_usd, order.amount_khr)],
                  [kmAdmin.common.cost, formatUsd(order.cost_usd)],
                  [
                    order.status === 'completed' ? kmAdmin.common.profit : kmAdmin.order.profitIfCompleted,
                    formatUsd(order.profit_usd),
                  ],
                  [kmAdmin.order.createdAt, formatKhTime(order.created_at)],
                  [kmAdmin.order.expiresAt, formatKhTime(order.expires_at)],
                  [kmAdmin.order.paidAt, formatKhTime(order.paid_at)],
                  [kmAdmin.order.completedAt, formatKhTime(order.completed_at)],
                ]}
              />
            </Card>
          </div>
          {order.fulfillment_attempts.length > 0 && (
            <>
              <h2 className="font-bold">{kmAdmin.order.attempts}</h2>
              <AttemptTable attempts={order.fulfillment_attempts} />
            </>
          )}
          <h2 className="font-bold">{kmAdmin.order.payments}</h2>
          {order.transactions.length === 0 ? (
            <p className="text-slate-600">{kmAdmin.order.noPayments}</p>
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
