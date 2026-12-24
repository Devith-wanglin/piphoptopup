import { useState } from 'react';
import { pauseRobux } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';

const getStatus = (isPaused, packages) => {
  if (isPaused) {
    return kmAdmin.robux.paused;
  }

  // The server asks the same question for the storefront.
  return packages.some((pkg) => pkg.is_active && pkg.primary_sku.startsWith('robux_viaid:'))
    ? kmAdmin.robux.onSale
    : kmAdmin.robux.noPackage;
};

/**
 * Stops the sale of Robux and starts it again. The packages and the gift cards stay as they are.
 */
export default function RobuxSale({ isPaused, packages, onSaved }) {
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const handleClick = async () => {
    setIsSaving(true);
    setError(null);
    try {
      await pauseRobux(!isPaused);
      onSaved(isPaused ? kmAdmin.robux.started : kmAdmin.robux.stopped);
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
          <p className="text-slate-600">{getStatus(isPaused, packages)}</p>
        </div>
        <Button size="small" variant="secondary" isLoading={isSaving} onClick={handleClick}>
          {isPaused ? kmAdmin.robux.start : kmAdmin.robux.stop}
        </Button>
      </div>
      {error && <Alert>{getErrorMessage(error)}</Alert>}
    </div>
  );
}
