import { lazy, Suspense } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import km from './locales/km';
import CheckoutPage from './pages/Checkout/CheckoutPage';

// Loaded on demand, so that customers do not download the admin panel.
const AdminRoutes = lazy(() => import('./pages/Admin/AdminRoutes'));

export default function App() {
  return (
    <Routes>
      <Route path="/" element={<CheckoutPage />} />
      <Route
        path="/admin/*"
        element={
          <Suspense fallback={<p className="p-6 text-slate-600">{km.common.loading}</p>}>
            <AdminRoutes />
          </Suspense>
        }
      />
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  );
}
