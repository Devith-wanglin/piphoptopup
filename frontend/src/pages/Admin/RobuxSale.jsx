import { useState } from 'react';
import { pauseRobux } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { isRobuxSku } from '../../utils/robux';

/**
 * Stops the sale of Robux and starts it again. Gift cards stay as they are. When all packages of Robux are inactive, the
 * server switches them on with the start.
 */
export default function RobuxSale({ isPaused, packages, onSaved }) {
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const robux = packages.filter((pkg) => isRobuxSku(pkg.primary_sku));
  const hasActive = robux.some((pkg) => pkg.is_active);
  const isOnSale = hasActive && !isPaused;

  const getStatus = () => {
    if (isOnSale) {
      return kmAdmin.robux.onSale;
    }

    if (robux.length === 0) {
      return kmAdmin.robux.noPackage;
    }

    return hasActive ? kmAdmin.robux.paused : kmAdmin.robux.allInactive;
  };

  const handleClick = async () => {
    setIsSaving(true);
    setError(null);
    try {
      await pauseRobux(isOnSale);
      onSaved(isOnSale ? kmAdmin.robux.stopped : kmAdmin.robux.started);
    } catch (saveError) {
      setError(saveError);
      setIsSaving(false);
    }
  };

  return (
    <div className="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="min-w-0 flex-1 basis-52">
          <p className="font-semibold">Robux Send</p>
          <p className="text-slate-600">{getStatus()}</p>
        </div>
        {robux.length > 0 && (
          <Button size="small" variant={isOnSale ? 'secondary' : 'primary'} isLoading={isSaving} onClick={handleClick}>
            {isOnSale ? kmAdmin.robux.stop : kmAdmin.robux.start}
          </Button>
        )}
      </div>
      {error && <Alert>{getErrorMessage(error)}</Alert>}
    </div>
  );
}
