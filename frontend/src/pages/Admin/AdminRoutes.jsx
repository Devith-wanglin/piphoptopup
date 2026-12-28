import { Navigate, Route, Routes } from 'react-router-dom';
import ActionCenterPage from './ActionCenterPage';
import AdminLayout from './AdminLayout';
import AlertsPage from './AlertsPage';
import DailyReportPage from './DailyReportPage';
import LoginPage from './LoginPage';
import OrderDetailPage from './OrderDetailPage';
import OrdersPage from './OrdersPage';
import PackagesPage from './PackagesPage';
import RobloxPinsPage from './RobloxPinsPage';
import StockHistoryPage from './StockHistoryPage';
import StockPage from './StockPage';
import SuppliersPage from './SuppliersPage';

export default function AdminRoutes() {
  return (
    <Routes>
      <Route path="login" element={<LoginPage />} />
      <Route element={<AdminLayout />}>
        <Route path="action-center" element={<ActionCenterPage />} />
        <Route path="alerts" element={<AlertsPage />} />
        <Route path="orders" element={<OrdersPage />} />
        <Route path="orders/:id" element={<OrderDetailPage />} />
        <Route path="packages" element={<PackagesPage />} />
        <Route path="reports" element={<DailyReportPage />} />
        <Route path="roblox/pins" element={<RobloxPinsPage />} />
        <Route path="inventory" element={<StockPage />} />
        <Route path="inventory/history" element={<StockHistoryPage />} />
        <Route path="suppliers" element={<SuppliersPage />} />
        <Route path="*" element={<Navigate to="/admin/orders" replace />} />
      </Route>
    </Routes>
  );
}
