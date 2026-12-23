import { useCallback } from 'react';
import { Navigate } from 'react-router-dom';
import { listOrders } from '../../api/admin/orders';
import Button from '../../components/Button';
import FetchStatus from '../../components/FetchStatus';
import Pagination from '../../components/Pagination';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import OrderTable from './OrderTable';

export default function OrderResults({ query, onPageChange }) {
  const load = useCallback(() => listOrders(Object.fromEntries(new URLSearchParams(query))), [query]);
  const { data, error, isLoading, reload } = useFetch(load);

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
      <div className="flex items-center justify-between gap-3">
        <p className="text-sm text-slate-600">{kmAdmin.orders.count(total)}</p>
        <Button size="small" variant="secondary" onClick={reload}>
          {kmAdmin.common.refresh}
        </Button>
      </div>
      {total === 0 ? (
        <p className="py-6 text-center text-slate-600">{kmAdmin.orders.none}</p>
      ) : (
        <OrderTable orders={data.data} query={query} />
      )}
      <Pagination page={page} lastPage={lastPage} onPageChange={onPageChange} />
    </>
  );
}
