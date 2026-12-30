import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { listSuppliers } from '../../api/admin/suppliers';
import Alert from '../../components/Alert';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import MappingFilters from './MappingFilters';
import MappingResults from './MappingResults';
import SupplierCard from './SupplierCard';

/**
 * What each supplier can tell us, and which of its products our packages are. The filters and the page live in the URL.
 */
export default function SuppliersPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const query = searchParams.toString();
  const { data: suppliers, error, isLoading, reload, refresh } = useFetch(listSuppliers);
  const [message, setMessage] = useState(null);

  const handleSaved = (text) => {
    setMessage(text);
    // The numbers on the cards.
    refresh();
  };

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.nav.suppliers}</h1>
      {message && <Alert tone="success">{message}</Alert>}
      {suppliers ? (
        <div className="grid items-start gap-4 md:grid-cols-2">
          {suppliers.map((supplier) => (
            <SupplierCard key={supplier.code} supplier={supplier} onSaved={handleSaved} />
          ))}
        </div>
      ) : (
        <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />
      )}
      <h2 className="font-bold">{kmAdmin.suppliers.mappings}</h2>
      <p className="max-w-3xl text-sm text-muted-foreground">{kmAdmin.suppliers.mappingsHint}</p>
      <MappingFilters query={query} onApply={setSearchParams} />
      <MappingResults
        key={query}
        query={query}
        onPageChange={(page) => setSearchParams({ ...Object.fromEntries(searchParams), page })}
        onSaved={handleSaved}
      />
    </>
  );
}
