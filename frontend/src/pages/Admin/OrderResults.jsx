import { useCallback } from 'react';
import { Navigate } from 'react-router-dom';
import { listOrders } from '../../api/admin/orders';
import Button from '../../components/Button';
import EmptyState from '../../components/EmptyState';
import FetchStatus from '../../components/FetchStatus';
import Pagination from '../../components/Pagination';
import StaleNotice from '../../components/StaleNotice';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';
import OrderTable from './OrderTable';

export default function OrderResults({ query, onPageChange }) {
  const load = useCallback(() => listOrders(Object.fromEntries(new URLSearchParams(query))), [query]);
  const { data, error, isLoading, loadedAt, reload, refresh } = useFetch(load);

  if (!data) {
    return <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />;
  }

  const { current_page: page, last_page: lastPage, total } = data.meta;

  // The list became shorter since this page was opened, for example because its last order was settled.
  if (page > lastPage) {
    const params = new URLSearchParams(query);
    params.set('page', lastPage);

    return <Navigate to={`?${params}`} replace />;
  }

  return (
    <>
      {error && <StaleNotice error={error} loadedAt={loadedAt} isLoading={isLoading} onRetry={refresh} />}
      <div className="flex items-center justify-between gap-3">
        <div role="status" className="text-sm text-slate-600">
          <p>{kmAdmin.orders.count(total)}</p>
          <p>{kmAdmin.common.loadedAt(formatKhTime(loadedAt))}</p>
        </div>
        <div className="shrink-0">
          <Button size="small" variant="secondary" isLoading={isLoading} onClick={refresh}>
            {kmAdmin.common.refresh}
          </Button>
        </div>
      </div>
      {total === 0 ? (
        <EmptyState>{kmAdmin.orders.none}</EmptyState>
      ) : (
        <OrderTable orders={data.data} query={query} />
      )}
      <Pagination page={page} lastPage={lastPage} onPageChange={onPageChange} />
    </>
  );
}
