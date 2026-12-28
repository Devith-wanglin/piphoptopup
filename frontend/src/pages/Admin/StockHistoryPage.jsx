import { useSearchParams } from 'react-router-dom';
import { listStockHistory } from '../../api/admin/inventory';
import PagedResults from '../../components/PagedResults';
import UrlFilters from '../../components/UrlFilters';
import kmAdmin from '../../locales/kmAdmin';
import { getStockStatus, STOCK_STATUSES } from '../../utils/stock';
import { SUPPLIER_OPTIONS } from '../../utils/suppliers';
import StockHistoryTable from './StockHistoryTable';

const FILTERS = [
  { name: 'supplier', label: kmAdmin.order.supplier, options: SUPPLIER_OPTIONS },
  { name: 'status', label: kmAdmin.stock.newStatus, options: STOCK_STATUSES.map((status) => [status, getStockStatus(status)]) },
  { name: 'from', label: kmAdmin.orders.from, type: 'date' },
  { name: 'to', label: kmAdmin.orders.to, type: 'date' },
];

export default function StockHistoryPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const query = searchParams.toString();

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.nav.stockHistory}</h1>
      <p className="max-w-3xl text-sm text-muted-foreground">{kmAdmin.stock.historyHint}</p>
      <UrlFilters id="history" searchLabel={kmAdmin.stock.search} filters={FILTERS} query={query} onApply={setSearchParams} />
      <PagedResults
        key={query}
        query={query}
        fetchPage={listStockHistory}
        emptyText={kmAdmin.stock.noHistory}
        onPageChange={(page) => setSearchParams({ ...Object.fromEntries(searchParams), page })}
      >
        {(changes) => <StockHistoryTable changes={changes} />}
      </PagedResults>
    </>
  );
}
