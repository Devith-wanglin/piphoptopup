import { ActivityIcon, BellRingIcon, ChartColumnIcon, ClipboardListIcon, HistoryIcon, LogOutIcon, PackageIcon, ReceiptTextIcon, TicketIcon, TruckIcon } from 'lucide-react';
import { useState } from 'react';
import { NavLink } from 'react-router-dom';
import { cn } from '@/lib/utils';
import { logout } from '../../api/admin/auth';
import useAdminSession from '../../hooks/useAdminSession';
import kmAdmin from '../../locales/kmAdmin';
import { clearAdminSession } from '../../utils/adminSession';

// Only pages that work. The other groups of Docs/SMART_INVENTORY_SYSTEM_SPEC.md, Section 12, follow with their pages.
const GROUPS = [
  {
    label: kmAdmin.nav.overview,
    links: [
      { to: '/admin/action-center', label: kmAdmin.nav.actionCenter, Icon: ClipboardListIcon },
      { to: '/admin/alerts', label: kmAdmin.nav.alerts, Icon: BellRingIcon },
    ],
  },
  {
    label: kmAdmin.nav.commerce,
    links: [
      { to: '/admin/orders', label: kmAdmin.nav.orders, Icon: ReceiptTextIcon },
      { to: '/admin/packages', label: kmAdmin.nav.packages, Icon: PackageIcon },
    ],
  },
  {
    label: kmAdmin.nav.inventory,
    links: [
      { to: '/admin/inventory', label: kmAdmin.nav.stock, Icon: ActivityIcon },
      { to: '/admin/inventory/history', label: kmAdmin.nav.stockHistory, Icon: HistoryIcon },
      { to: '/admin/roblox/pins', label: 'Roblox PIN', Icon: TicketIcon },
      { to: '/admin/suppliers', label: kmAdmin.nav.suppliers, Icon: TruckIcon },
    ],
  },
  { label: kmAdmin.nav.finance, links: [{ to: '/admin/reports', label: kmAdmin.nav.reports, Icon: ChartColumnIcon }] },
];

const ITEM_CLASS =
  'flex min-h-11 w-full items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50 [&>svg]:size-5 [&>svg]:shrink-0';

/**
 * The menu and the account, for the sidebar of large screens and the sheet of small ones.
 */
export default function AdminNav({ onNavigate, alertCount = 0, actionCount = 0 }) {
  const session = useAdminSession();
  const [isLoggingOut, setIsLoggingOut] = useState(false);

  const handleLogout = async () => {
    setIsLoggingOut(true);
    // When the server cannot be reached, this device still forgets the token, and the token expires by itself.
    await logout().catch(() => {});
    clearAdminSession();
  };

  return (
    <>
      <nav aria-label={kmAdmin.nav.label} className="flex flex-1 flex-col gap-5 overflow-y-auto p-3">
        {GROUPS.map(({ label, links }) => (
          <div key={label}>
            <p className="px-3 pb-1 text-xs font-semibold text-muted-foreground">{label}</p>
            <ul aria-label={label} className="flex flex-col gap-1">
              {links.map(({ to, label: linkLabel, Icon }) => {
                const count = to === '/admin/alerts' ? alertCount : (to === '/admin/action-center' ? actionCount : 0);
                const badgeText = count > 0 ? (to === '/admin/action-center' ? kmAdmin.actionCenter.badge(count) : kmAdmin.alerts.badge(count)) : '';

                return (
                  <li key={to}>
                    <NavLink
                      to={to}
                      // The history is a page of its own, although its address starts like the one of the stock.
                      end={to === '/admin/inventory'}
                      onClick={onNavigate}
                      aria-label={count > 0 ? `${linkLabel} ${badgeText}` : undefined}
                      className={({ isActive }) =>
                        cn(ITEM_CLASS, isActive && 'bg-accent font-semibold text-accent-foreground hover:bg-accent hover:text-accent-foreground')
                      }
                    >
                      <Icon aria-hidden="true" />
                      {linkLabel}
                      {count > 0 && (
                        <span
                          aria-hidden="true"
                          className="ml-auto min-w-6 rounded-full bg-destructive px-1.5 py-0.5 text-center text-xs font-semibold text-destructive-foreground"
                        >
                          {count}
                        </span>
                      )}
                    </NavLink>
                  </li>
                );
              })}
            </ul>
          </div>
        ))}
      </nav>
      <div className="border-t border-border p-3">
        <p className="truncate px-3 pb-1 text-sm text-muted-foreground" title={session?.user.email}>
          {session?.user.email}
        </p>
        <button type="button" disabled={isLoggingOut} onClick={handleLogout} className={ITEM_CLASS}>
          <LogOutIcon aria-hidden="true" />
          {kmAdmin.nav.logOut}
        </button>
      </div>
    </>
  );
}
