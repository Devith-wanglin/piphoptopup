import { MenuIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { getActionCenterSummary } from '../../api/admin/actionCenter';
import { getAlertSummary } from '../../api/admin/alerts';
import { Link, Navigate, Outlet, useLocation } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import useAdminSession from '../../hooks/useAdminSession';
import useRobloxLiveStock, { ADMIN_POLL_MS } from '../../hooks/useRobloxLiveStock';
import Alert from '../../components/Alert';
import kmAdmin from '../../locales/kmAdmin';
import { formatUsd } from '../../utils/format';
import AdminNav from './AdminNav';
import LimbloxIndicator from './LimbloxIndicator';

/**
 * Frame of all admin pages. Without a session it opens the login page, which then leads back here.
 */
export default function AdminLayout() {
  const session = useAdminSession();
  const location = useLocation();
  const [isMenuOpen, setIsMenuOpen] = useState(false);
  const [alertCount, setAlertCount] = useState(0);
  const [actionCount, setActionCount] = useState(0);
  const [lowBalances, setLowBalances] = useState([]);
  const { stock, reload: reloadStock } = useRobloxLiveStock(Boolean(session), ADMIN_POLL_MS);

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [location.pathname]);

  useEffect(() => {
    if (!session) {
      return undefined;
    }
    let isCurrent = true;
    const loadSummary = () => {
      getAlertSummary()
        .then((summary) => {
          if (isCurrent) {
            setAlertCount(Number(summary?.open) || 0);
            setLowBalances(summary?.low_balances ?? []);
          }
        })
        .catch(() => {});
      getActionCenterSummary()
        .then((summary) => {
          if (isCurrent) {
            setActionCount(Number(summary?.active) || 0);
          }
        })
        .catch(() => {});
    };
    loadSummary();
    const timer = setInterval(loadSummary, 30000);

    return () => {
      isCurrent = false;
      clearInterval(timer);
    };
  }, [location.pathname, session]);

  if (!session) {
    return <Navigate to="/admin/login" replace state={{ from: location }} />;
  }

  return (
    <div className="lg:grid lg:grid-cols-[16rem_minmax(0,1fr)]">
      <div className="sticky top-0 hidden h-dvh flex-col border-r border-border bg-card lg:flex">
        <p className="px-6 pt-5 text-lg font-bold">Piphoptopup Admin</p>
        <LimbloxIndicator stock={stock} className="px-6 pt-1" />
        <AdminNav alertCount={alertCount} actionCount={actionCount} />
      </div>
      <div>
        <header className="sticky top-0 z-10 flex items-center gap-2 border-b border-border bg-card px-2 py-1.5 lg:hidden">
          <Sheet open={isMenuOpen} onOpenChange={setIsMenuOpen}>
            <SheetTrigger asChild>
              <Button variant="ghost" size="icon" className="size-11" aria-label={kmAdmin.nav.open}>
                <MenuIcon />
              </Button>
            </SheetTrigger>
            {/* The title says enough, so there is no description. */}
            <SheetContent aria-describedby={undefined}>
              <SheetTitle className="px-6 pt-4">Piphoptopup Admin</SheetTitle>
              <AdminNav onNavigate={() => setIsMenuOpen(false)} alertCount={alertCount} actionCount={actionCount} />
            </SheetContent>
          </Sheet>
          <p className="min-w-0 truncate text-lg font-bold">Piphoptopup Admin</p>
          {/* Without the time, because there is no room for it next to the title. */}
          <LimbloxIndicator stock={stock} className="ml-auto shrink-0 flex-col items-end [&_time]:hidden" />
        </header>
        <main className="mx-auto max-w-6xl space-y-4 px-4 py-6">
          {lowBalances.length > 0 && (
            <Alert tone="warning">
              {lowBalances.map(({ code, name, balance_usd: balance, low_balance_usd: limit }) => (
                <p key={code}>{kmAdmin.balance.warning(name, formatUsd(balance), formatUsd(limit))}</p>
              ))}
              <Link to="/admin/suppliers" className="font-semibold underline underline-offset-4">
                {kmAdmin.balance.open}
              </Link>
            </Alert>
          )}
          <Outlet context={{ stock, reloadStock }} />
        </main>
      </div>
    </div>
  );
}
