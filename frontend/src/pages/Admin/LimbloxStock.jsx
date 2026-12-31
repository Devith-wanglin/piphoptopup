import { useEffect, useState } from 'react';
import { useOutletContext } from 'react-router-dom';
import { listRobuxRoutes } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import FetchStatus from '../../components/FetchStatus';
import useFetch from '../../hooks/useFetch';
import { ADMIN_POLL_MS } from '../../hooks/useRobloxLiveStock';
import useSupplierRefresh from '../../hooks/useSupplierRefresh';
import kmAdmin from '../../locales/kmAdmin';
import RefreshResult from './RefreshResult';
import RobuxSale from './RobuxSale';

/**
 * The routes of Robux with the stock of LimbLox, above the packages of Roblox. `onChanged` is called when the packages may have
 * changed too.
 */
export default function LimbloxStock({ onChanged }) {
  const { data: routes, error, isLoading, reload, refresh } = useFetch(listRobuxRoutes);
  const { reloadStock } = useOutletContext();
  const [message, setMessage] = useState(null);
  const check = useSupplierRefresh('limblox', () => {
    refresh();
    reloadStock();
  });

  useEffect(() => {
    const timer = setInterval(() => {
      if (document.visibilityState === 'visible') {
        refresh();
      }
    }, ADMIN_POLL_MS);

    return () => clearInterval(timer);
  }, [refresh]);

  const handleSaved = (text) => {
    setMessage(text);
    refresh();
    onChanged();
  };

  return (
    <Card>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 className="font-bold">{kmAdmin.robux.title}</h3>
        <Button size="small" variant="secondary" isLoading={check.isChecking} onClick={check.start}>
          {check.isChecking ? kmAdmin.stock.checking : kmAdmin.stock.checkNow} <span className="sr-only">LimbLox</span>
        </Button>
      </div>
      <p className="text-sm text-muted-foreground">{kmAdmin.robux.hint}</p>
      <RefreshResult runs={check.runs} error={check.error} />
      {message && <Alert tone="success">{message}</Alert>}
      {routes ? (
        <ul className="divide-y divide-border">
          {routes.map((route) => (
            <RobuxSale key={route.route} route={route} onSaved={handleSaved} />
          ))}
        </ul>
      ) : (
        <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />
      )}
    </Card>
  );
}
