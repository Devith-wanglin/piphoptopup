import { useCallback } from 'react';
import { Navigate } from 'react-router-dom';
import { listOrders } from '../../api/admin/orders';
import Button from '../../components/Button';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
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
        <p className="text-sm text-slate-600">{total === 1 ? '1 order' : `${total} orders`}</p>
        <Button size="small" variant="secondary" onClick={reload}>
          Refresh
        </Button>
      </div>
      {total === 0 ? (
        <p className="py-6 text-center text-slate-600">No orders match these filters.</p>
      ) : (
        <OrderTable orders={data.data} query={query} />
      )}
      {lastPage > 1 && (
        <nav aria-label="Pages" className="flex items-center justify-between gap-3">
          <Button size="small" variant="secondary" disabled={page <= 1} onClick={() => onPageChange(page - 1)}>
            Previous
          </Button>
          <p className="text-sm text-slate-600">
            Page {page} of {lastPage}
          </p>
          <Button size="small" variant="secondary" disabled={page >= lastPage} onClick={() => onPageChange(page + 1)}>
            Next
          </Button>
        </nav>
      )}
    </>
  );
}
