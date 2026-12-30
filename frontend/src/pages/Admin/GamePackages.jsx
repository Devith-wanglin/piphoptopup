import { useCallback, useState } from 'react';
import { listPackages } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import EmptyState from '../../components/EmptyState';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import { getGameName } from '../../utils/games';
import LimbloxStock from './LimbloxStock';
import PackageFormModal from './PackageFormModal';
import PackageTable from './PackageTable';
import RobuxSale from './RobuxSale';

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

  const handleSaved = (text) => {
    setOpenPackage(null);
    setMessage(text);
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
      {gameSlug === 'roblox' && <LimbloxStock />}
      {message && <Alert tone="success">{message}</Alert>}
      {!data && <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />}
      {data && gameSlug === 'roblox' && (
        <RobuxSale isPaused={data.game.robux_paused} packages={data.data} onSaved={handleSaved} />
      )}
      {data?.data.length === 0 && <EmptyState>{kmAdmin.packages.none}</EmptyState>}
      {data?.data.length > 0 && (
        <PackageTable packages={data.data} isRobuxPaused={data.game.robux_paused} onEdit={handleOpen} />
      )}
      {openPackage && (
        <PackageFormModal
          pkg={openPackage}
          game={data.game}
          onSaved={(pkg) => handleSaved(kmAdmin.packages.saved(pkg.name))}
          onClose={() => setOpenPackage(null)}
        />
      )}
    </>
  );
}
