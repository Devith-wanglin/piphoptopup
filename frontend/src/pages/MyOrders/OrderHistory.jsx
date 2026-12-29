import { LogOutIcon } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { logout } from '../../api/auth';
import { listMyOrders } from '../../api/orders';
import EmptyState from '../../components/EmptyState';
import Pagination from '../../components/Pagination';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import { formatKhTime, formatPrice } from '../../utils/format';
import { getGameName } from '../../utils/games';
import { formatPlayerId } from '../../utils/playerId';
import { translate } from '../../utils/translate';
import ErrorAlert from '../Checkout/ErrorAlert';
import Loading from './Loading';

const STATUS_VARIANTS = {
  pending_payment: 'outline',
  paid: 'secondary',
  processing: 'secondary',
  completed: 'success',
  manual_review: 'warning',
  failed: 'destructive',
};

function OrderCard({ order }) {
  const rows = [
    [km.fields.game, getGameName(order.game)],
    [km.fields.package, translate(order.package_name)],
    [km.fields.player, formatPlayerId(order.player_id, order.zone_id)],
    [km.fields.amount, formatPrice(order.amount_usd, order.amount_khr)],
    [km.myOrders.time, formatKhTime(order.created_at)],
  ];

  return (
    <li className="rounded-2xl border border-white/10 bg-white/[0.04] p-4 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
        <h3 className="select-all text-base font-semibold tabular-nums">{order.order_number}</h3>
        <Badge variant={STATUS_VARIANTS[order.status]}>{km.myOrders.status[order.status]}</Badge>
      </div>
      <dl className="mt-2">
        {rows.map(([label, value]) => (
          <div key={label} className="flex items-baseline justify-between gap-4 py-1">
            <dt className="shrink-0 text-muted-foreground">{label}</dt>
            <dd className="min-w-0 break-words text-right font-medium tabular-nums">{value}</dd>
          </div>
        ))}
      </dl>
    </li>
  );
}

/**
 * `onSessionEnd` is called after a logout, and when the server does not know the customer any more.
 */
export default function OrderHistory({ customer, onSessionEnd }) {
  const [page, setPage] = useState(1);
  const loadPage = useCallback(() => listMyOrders(page), [page]);
  const { data, error, reload } = useFetch(loadPage);
  const [logoutError, setLogoutError] = useState(null);
  const [isLoggingOut, setIsLoggingOut] = useState(false);

  const isSessionOver = [error, logoutError].some((problem) => problem?.code === 'UNAUTHENTICATED');
  // The list of the previous page is still there while the next one loads.
  const isPageLoaded = data?.meta.current_page === page;

  useEffect(() => {
    if (isSessionOver) {
      onSessionEnd();
    }
  }, [isSessionOver, onSessionEnd]);

  const handleLogout = async () => {
    setIsLoggingOut(true);
    setLogoutError(null);
    try {
      await logout();
      onSessionEnd();
    } catch (requestError) {
      setLogoutError(requestError);
      setIsLoggingOut(false);
    }
  };

  if (isSessionOver) {
    return null;
  }

  return (
    <>
      <div className="flex items-center justify-between gap-3">
        <div className="min-w-0">
          <h2 className="text-lg font-semibold">{km.myOrders.title}</h2>
          <p className="truncate text-sm text-muted-foreground">{customer.name}</p>
        </div>
        <Button variant="outline" size="md" disabled={isLoggingOut} onClick={handleLogout} className="px-3 text-sm">
          <LogOutIcon aria-hidden="true" />
          {km.account.logOut}
        </Button>
      </div>
      {logoutError && <ErrorAlert error={logoutError} />}
      {error && <ErrorAlert error={error} onRetry={reload} />}
      {!error && !isPageLoaded && <Loading />}
      {isPageLoaded && data.meta.total === 0 && <EmptyState>{km.myOrders.none}</EmptyState>}
      {isPageLoaded && data.meta.total > 0 && (
        <ul className="flex flex-col gap-3">
          {data.data.map((order) => (
            <OrderCard key={order.order_number} order={order} />
          ))}
        </ul>
      )}
      {data && <Pagination page={page} lastPage={data.meta.last_page} onPageChange={setPage} />}
    </>
  );
}
