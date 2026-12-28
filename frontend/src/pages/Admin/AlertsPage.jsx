import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { listAlerts } from '../../api/admin/alerts';
import Alert from '../../components/Alert';
import PagedResults from '../../components/PagedResults';
import UrlFilters from '../../components/UrlFilters';
import kmAdmin from '../../locales/kmAdmin';
import { ALERT_SEVERITIES, ALERT_STATUSES, getAlertStatus, getSeverity } from '../../utils/alerts';
import { SUPPLIER_OPTIONS } from '../../utils/suppliers';
import AlertModal from './AlertModal';
import AlertSummary from './AlertSummary';
import AlertTable from './AlertTable';

const FILTERS = [
  { name: 'status', label: kmAdmin.common.status, options: ALERT_STATUSES.map((status) => [status, getAlertStatus(status).label]) },
  { name: 'severity', label: kmAdmin.alerts.severity, options: ALERT_SEVERITIES.map((severity) => [severity, getSeverity(severity).label]) },
  { name: 'supplier', label: kmAdmin.order.supplier, options: SUPPLIER_OPTIONS },
  { name: 'from', label: kmAdmin.orders.from, type: 'date' },
  { name: 'to', label: kmAdmin.orders.to, type: 'date' },
];

export default function AlertsPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const query = searchParams.toString();
  const [version, setVersion] = useState(1);
  const [message, setMessage] = useState(null);
  const [openId, setOpenId] = useState(null);

  const handleChanged = (text) => {
    setMessage(text);
    setVersion((previous) => previous + 1);
  };

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.nav.alerts}</h1>
      <p className="max-w-3xl text-sm text-muted-foreground">{kmAdmin.alerts.hint}</p>
      <AlertSummary key={`${query}|${version}`} />
      {message && <Alert tone="success">{message}</Alert>}
      <UrlFilters id="alerts" searchLabel={kmAdmin.alerts.search} filters={FILTERS} query={query} onApply={setSearchParams} />
      <PagedResults
        key={`${query}|${version}`}
        query={query}
        fetchPage={listAlerts}
        emptyText={kmAdmin.alerts.none}
        onPageChange={(page) => setSearchParams({ ...Object.fromEntries(searchParams), page })}
      >
        {(alerts) => <AlertTable alerts={alerts} onOpen={setOpenId} />}
      </PagedResults>
      {openId !== null && <AlertModal alertId={openId} onChanged={handleChanged} onClose={() => setOpenId(null)} />}
    </>
  );
}
