import { useEffect, useState } from 'react';
import { useOutletContext, useSearchParams } from 'react-router-dom';
import { getStockSummary, listStock } from '../../api/admin/inventory';
import Alert from '../../components/Alert';
import FetchStatus from '../../components/FetchStatus';
import PagedResults from '../../components/PagedResults';
import StaleNotice from '../../components/StaleNotice';
import UrlFilters from '../../components/UrlFilters';
import useFetch from '../../hooks/useFetch';
import { ADMIN_POLL_MS } from '../../hooks/useRobloxLiveStock';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { GAMES } from '../../utils/games';
import { getStockStatus, STOCK_STATUSES } from '../../utils/stock';
import { SUPPLIER_OPTIONS } from '../../utils/suppliers';
import HealthCard from './HealthCard';
import StockTable from './StockTable';
import StockTrends from './StockTrends';

const FILTERS = [
  { name: 'supplier', label: kmAdmin.order.supplier, options: SUPPLIER_OPTIONS },
  { name: 'status', label: kmAdmin.common.status, options: STOCK_STATUSES.map((status) => [status, getStockStatus(status)]) },
  {
    name: 'freshness',
    label: kmAdmin.stock.freshness,
    options: [
      ['fresh', kmAdmin.stock.fresh],
      ['stale', kmAdmin.stock.stale],
    ],
  },
  { name: 'game', label: km.fields.game, options: GAMES.map(({ slug, name }) => [slug, name]) },
];

/**
 * What the suppliers have in stock. The filters and the page of the list live in the URL.
 */
export default function StockPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const query = searchParams.toString();
  const { data: summary, error, isLoading, loadedAt, reload, refresh } = useFetch(getStockSummary);
  const { reloadStock } = useOutletContext();
  // Goes up after every check, so that the charts and the list load the new data.
  const [version, setVersion] = useState(1);

  // Only the cards. The list and the charts would jump while somebody reads them.
  useEffect(() => {
    const timer = setInterval(() => {
      if (document.visibilityState === 'visible') {
        refresh();
      }
    }, ADMIN_POLL_MS);

    return () => clearInterval(timer);
  }, [refresh]);

  const handleChecked = () => {
    refresh();
    reloadStock();
    setVersion((previous) => previous + 1);
  };

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.nav.stock}</h1>
      {summary ? (
        <>
          {error && <StaleNotice error={error} loadedAt={loadedAt} isLoading={isLoading} onRetry={refresh} />}
          {!summary.is_automatic && <Alert tone="warning">{kmAdmin.stock.notAutomatic}</Alert>}
          <div className="grid items-start gap-4 xl:grid-cols-2">
            {summary.suppliers.map((supplier) => (
              <HealthCard key={supplier.code} supplier={supplier} onChecked={handleChecked} />
            ))}
          </div>
        </>
      ) : (
        <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />
      )}
      <StockTrends key={`trends-${version}`} />
      <h2 className="font-bold">{kmAdmin.stock.byPackage}</h2>
      <UrlFilters id="stock" searchLabel={kmAdmin.stock.search} filters={FILTERS} query={query} onApply={setSearchParams} />
      <PagedResults
        key={`${query}|${version}`}
        query={query}
        fetchPage={listStock}
        emptyText={kmAdmin.stock.none}
        onPageChange={(page) => setSearchParams({ ...Object.fromEntries(searchParams), page })}
      >
        {(items) => <StockTable items={items} />}
      </PagedResults>
    </>
  );
}
