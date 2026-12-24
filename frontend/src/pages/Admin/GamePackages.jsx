import { useCallback, useState } from 'react';
import { listPackages } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import { getGameName } from '../../utils/games';
import PackageFormModal from './PackageFormModal';
import PackageTable from './PackageTable';

export default function GamePackages({ gameSlug }) {
  const loadPackages = useCallback(() => listPackages(gameSlug), [gameSlug]);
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
    setMessage(kmAdmin.packages.saved(pkg.name));
    reload();
  };

  return (
    <>
      <div className="flex items-center justify-between gap-3">
        <h2 className="font-bold">{getGameName(gameSlug)}</h2>
        <Button size="small" disabled={!data} onClick={() => handleOpen({})}>
          {kmAdmin.packages.create}
        </Button>
      </div>
      {message && <Alert tone="success">{message}</Alert>}
      {!data && <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />}
      {data?.data.length === 0 && <p className="py-6 text-center text-slate-600">{kmAdmin.packages.none}</p>}
      {data?.data.length > 0 && <PackageTable packages={data.data} onEdit={handleOpen} />}
      {openPackage && (
        <PackageFormModal
          pkg={openPackage}
          game={data.game}
          onSaved={handleSaved}
          onClose={() => setOpenPackage(null)}
        />
      )}
    </>
  );
}
