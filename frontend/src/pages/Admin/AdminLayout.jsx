import { useEffect, useState } from 'react';
import { Navigate, NavLink, Outlet, useLocation } from 'react-router-dom';
import { logout } from '../../api/admin/auth';
import useAdminSession from '../../hooks/useAdminSession';
import kmAdmin from '../../locales/kmAdmin';
import { clearAdminSession } from '../../utils/adminSession';

const LINKS = [
  ['/admin/orders', kmAdmin.nav.orders],
  ['/admin/packages', kmAdmin.nav.packages],
  ['/admin/reports', kmAdmin.nav.reports],
  ['/admin/roblox/pins', 'Roblox PIN'],
];

const LINK_CLASS = 'rounded-lg px-3 py-2 text-sm font-semibold hover:bg-indigo-600';

/**
 * Frame of all admin pages. Without a session it opens the login page, which then leads back here.
 */
export default function AdminLayout() {
  const session = useAdminSession();
  const location = useLocation();
  const [isLoggingOut, setIsLoggingOut] = useState(false);

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [location.pathname]);

  if (!session) {
    return <Navigate to="/admin/login" replace state={{ from: location }} />;
  }

  const handleLogout = async () => {
    setIsLoggingOut(true);
    // When the server cannot be reached, this device still forgets the token, and the token expires by itself.
    await logout().catch(() => {});
    clearAdminSession();
  };

  return (
    <>
      <header className="bg-indigo-700 text-white">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
          <p className="text-lg font-bold">TopUpKH Admin</p>
          <div className="ml-auto flex min-w-0 items-center gap-2 text-sm sm:order-last">
            <span className="truncate text-indigo-100">{session.user.email}</span>
            <button type="button" disabled={isLoggingOut} onClick={handleLogout} className={LINK_CLASS}>
              {kmAdmin.nav.logOut}
            </button>
          </div>
          <nav aria-label={kmAdmin.nav.label} className="-mx-3 flex w-full sm:mx-0 sm:w-auto">
            {LINKS.map(([to, label]) => (
              <NavLink key={to} to={to} className={({ isActive }) => `${LINK_CLASS} ${isActive ? 'bg-indigo-900' : ''}`}>
                {label}
              </NavLink>
            ))}
          </nav>
        </div>
      </header>
      <main className="mx-auto max-w-6xl space-y-4 px-4 py-6">
        <Outlet />
      </main>
    </>
  );
}
