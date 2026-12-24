import { useSearchParams } from 'react-router-dom';
import kmAdmin from '../../locales/kmAdmin';
import OrderFilters from './OrderFilters';
import OrderResults from './OrderResults';

/**
 * The filters and the page number live in the URL, so "back" from an order leads to the same list.
 */
export default function OrdersPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const query = searchParams.toString();

  const handlePageChange = (page) => setSearchParams({ ...Object.fromEntries(searchParams), page });

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.nav.orders}</h1>
      <OrderFilters query={query} onApply={setSearchParams} />
      <OrderResults key={query} query={query} onPageChange={handlePageChange} />
    </>
  );
}
