import { useCallback, useState } from 'react';
import { Navigate } from 'react-router-dom';
import { listMappings } from '../../api/admin/suppliers';
import EmptyState from '../../components/EmptyState';
import FetchStatus from '../../components/FetchStatus';
import Pagination from '../../components/Pagination';
import StaleNotice from '../../components/StaleNotice';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import MappingModal from './MappingModal';
import MappingTable from './MappingTable';

export default function MappingResults({ query, onPageChange, onSaved }) {
  const load = useCallback(() => listMappings(Object.fromEntries(new URLSearchParams(query))), [query]);
  const { data, error, isLoading, loadedAt, reload, refresh } = useFetch(load);
  const [openMapping, setOpenMapping] = useState(null);

  if (!data) {
    return <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />;
  }

  const { current_page: page, last_page: lastPage, total } = data.meta;

  // The last mapping of this page has got another state and no longer fits the filter.
  if (page > lastPage) {
    const params = new URLSearchParams(query);
    params.set('page', lastPage);

    return <Navigate to={`?${params}`} replace />;
  }

  const handleSaved = (mapping) => {
    setOpenMapping(null);
    refresh();
    onSaved(kmAdmin.packages.saved(mapping.package.name));
  };

  return (
    <>
      {error && <StaleNotice error={error} loadedAt={loadedAt} isLoading={isLoading} onRetry={refresh} />}
      {total === 0 ? (
        <EmptyState>{kmAdmin.suppliers.none}</EmptyState>
      ) : (
        <MappingTable mappings={data.data} onOpen={setOpenMapping} />
      )}
      <Pagination page={page} lastPage={lastPage} onPageChange={onPageChange} />
      {openMapping && <MappingModal mapping={openMapping} onSaved={handleSaved} onClose={() => setOpenMapping(null)} />}
    </>
  );
}
