import { useCallback } from 'react';
import { Navigate } from 'react-router-dom';
import useFetch from '../hooks/useFetch';
import kmAdmin from '../locales/kmAdmin';
import { formatKhTime } from '../utils/format';
import Button from './Button';
import EmptyState from './EmptyState';
import FetchStatus from './FetchStatus';
import Pagination from './Pagination';
import StaleNotice from './StaleNotice';

/**
 * One page of a list from the server, with all of its states. `fetchPage` gets the filters of the URL and must be the same
 * function on every render. `children` turns the rows into a table.
 */
export default function PagedResults({ query, fetchPage, emptyText, onPageChange, children }) {
  const load = useCallback(() => fetchPage(Object.fromEntries(new URLSearchParams(query))), [fetchPage, query]);
  const { data, error, isLoading, loadedAt, reload, refresh } = useFetch(load);

  if (!data) {
    return <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />;
  }

  const { current_page: page, last_page: lastPage, total } = data.meta;

  // The list became shorter since this page was opened.
  if (page > lastPage) {
    const params = new URLSearchParams(query);
    params.set('page', lastPage);

    return <Navigate to={`?${params}`} replace />;
  }

  return (
    <>
      {error && <StaleNotice error={error} loadedAt={loadedAt} isLoading={isLoading} onRetry={refresh} />}
      <div className="flex items-center justify-between gap-3">
        <div role="status" className="text-sm text-muted-foreground">
          <p>{kmAdmin.stock.count(total)}</p>
          <p>{kmAdmin.common.loadedAt(formatKhTime(loadedAt))}</p>
        </div>
        <div className="shrink-0">
          <Button size="small" variant="secondary" isLoading={isLoading} onClick={refresh}>
            {kmAdmin.common.refresh}
          </Button>
        </div>
      </div>
      {total === 0 ? <EmptyState>{emptyText}</EmptyState> : children(data.data)}
      <Pagination page={page} lastPage={lastPage} onPageChange={onPageChange} />
    </>
  );
}
