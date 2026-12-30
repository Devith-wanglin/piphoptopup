import { useOutletContext } from 'react-router-dom';
import Button from '../../components/Button';
import Card from '../../components/Card';
import useSupplierRefresh from '../../hooks/useSupplierRefresh';
import kmAdmin from '../../locales/kmAdmin';
import LimbloxIndicator from './LimbloxIndicator';
import RefreshResult from './RefreshResult';

/**
 * The stock of LimbLox above the packages of Roblox, with a button that asks LimbLox now.
 */
export default function LimbloxStock() {
  const { stock, reloadStock } = useOutletContext();
  const { isChecking, runs, error, start } = useSupplierRefresh('limblox', reloadStock);

  return (
    <Card>
      <div className="flex flex-wrap items-center gap-3">
        <LimbloxIndicator stock={stock} className="text-sm" />
        <Button size="small" variant="secondary" isLoading={isChecking} onClick={start}>
          {isChecking ? kmAdmin.stock.checking : kmAdmin.stock.checkNow} <span className="sr-only">LimbLox</span>
        </Button>
      </div>
      <p className="text-sm text-muted-foreground">{kmAdmin.stock.instantOnly}</p>
      <RefreshResult runs={runs} error={error} />
    </Card>
  );
}
