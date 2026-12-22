import { useState } from 'react';
import { listPackages } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import PackageFormModal from './PackageFormModal';
import PackageTable from './PackageTable';

// Phase 1 sells one game.
const loadPackages = () => listPackages('mlbb');

export default function PackagesPage() {
  const { data, error, isLoading, reload } = useFetch(loadPackages);
  // Closed: null. New package: {}. Edit: the package.
  const [openPackage, setOpenPackage] = useState(null);
  const [message, setMessage] = useState(null);

  const handleOpen = (pkg) => {
    setMessage(null);
    setOpenPackage(pkg);
  };

  const handleSaved = (pkg) => {
    setOpenPackage(null);
    setMessage(`Saved ${pkg.name}.`);
    reload();
  };

  return (
    <>
      <div className="flex items-center justify-between gap-3">
        <h1 className="text-2xl font-bold">Packages</h1>
        <Button size="small" disabled={!data} onClick={() => handleOpen({})}>
          New package
        </Button>
      </div>
      {message && <Alert tone="success">{message}</Alert>}
      {!data && <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />}
      {data?.data.length === 0 && <p className="py-6 text-center text-slate-600">There are no packages yet.</p>}
      {data?.data.length > 0 && <PackageTable packages={data.data} onEdit={handleOpen} />}
      {openPackage && (
        <PackageFormModal
          pkg={openPackage}
          gameId={data.game.id}
          onSaved={handleSaved}
          onClose={() => setOpenPackage(null)}
        />
      )}
    </>
  );
}
