import { useCallback, useState } from 'react';
import { Link } from 'react-router-dom';
import { acknowledgeAlert, getAlert, resolveAlert } from '../../api/admin/alerts';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import DetailList from '../../components/DetailList';
import Field from '../../components/Field';
import FetchStatus from '../../components/FetchStatus';
import Modal from '../../components/Modal';
import Table from '../../components/Table';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { contextRows, getAlertType, linksOf } from '../../utils/alerts';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatKhTime } from '../../utils/format';
import { AlertStatusBadge, DeliveryBadge, SeverityBadge } from './AlertBadges';

const DELIVERY_COLUMNS = [
  kmAdmin.common.status,
  kmAdmin.alerts.labels.attempts,
  kmAdmin.alerts.labels.lastAttempt,
  kmAdmin.alerts.labels.nextAttempt,
  kmAdmin.alerts.labels.deliveredAt,
  kmAdmin.alerts.labels.error,
];

const canAct = (status) => status === 'OPEN' || status === 'ACKNOWLEDGED';

export default function AlertModal({ alertId, onChanged, onClose }) {
  const load = useCallback(() => getAlert(alertId), [alertId]);
  const { data: fetched, error: loadError, isLoading, reload } = useFetch(load);
  const [updated, setUpdated] = useState(null);
  const [note, setNote] = useState('');
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [isSaving, setIsSaving] = useState(false);
  const detail = updated ?? fetched;

  const run = async (action, message) => {
    setIsSaving(true);
    setError(null);
    try {
      setUpdated(await action());
      setNotice(message);
      onChanged(message);
    } catch (actionError) {
      setError(actionError);
    } finally {
      setIsSaving(false);
    }
  };

  const handleResolve = (event) => {
    event.preventDefault();
    run(() => resolveAlert(alertId, note.trim()), kmAdmin.alerts.resolved);
  };

  const deliveryRows = (detail?.deliveries ?? []).map((delivery) => (
    <tr key={delivery.id}>
      <td className="px-4 py-3">
        <DeliveryBadge status={delivery.status} />
        <span className="mt-1 block text-xs text-muted-foreground">{formatKhTime(delivery.created_at)}</span>
      </td>
      <td className="px-4 py-3">{delivery.attempts}</td>
      <td className="whitespace-nowrap px-4 py-3">{formatKhTime(delivery.last_attempt_at) ?? '-'}</td>
      <td className="whitespace-nowrap px-4 py-3">{formatKhTime(delivery.next_attempt_at) ?? '-'}</td>
      <td className="whitespace-nowrap px-4 py-3">{formatKhTime(delivery.delivered_at) ?? '-'}</td>
      <td className="max-w-64 break-words px-4 py-3 text-muted-foreground">{delivery.last_error ?? '-'}</td>
    </tr>
  ));

  return (
    <Modal title={kmAdmin.alerts.detailTitle} isLocked={isSaving} onClose={onClose}>
      {!detail && <FetchStatus isLoading={isLoading} error={loadError} onRetry={reload} />}
      {detail && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-base font-bold">{getAlertType(detail.type)}</h3>
            <SeverityBadge severity={detail.severity} />
            <AlertStatusBadge status={detail.status} />
          </div>
          {notice && <Alert tone="success">{notice}</Alert>}
          {error && <Alert>{kmAdmin.alerts.errors[error.code] ?? getErrorMessage(error)}</Alert>}
          <DetailList
            rows={[
              [kmAdmin.alerts.columns.detectedAt, formatKhTime(detail.detected_at)],
              [kmAdmin.alerts.labels.lastSeenAt, formatKhTime(detail.last_seen_at)],
              [kmAdmin.alerts.labels.acknowledgedAt, formatKhTime(detail.acknowledged_at)],
              [kmAdmin.alerts.labels.acknowledgedBy, detail.acknowledged_by],
              [kmAdmin.alerts.labels.resolvedAt, formatKhTime(detail.resolved_at)],
              [kmAdmin.alerts.labels.resolvedBy, detail.resolved_by],
              [kmAdmin.alerts.labels.resolutionNote, detail.resolution_note],
            ]}
          />
          {linksOf(detail).map(([label, text, to]) => (
            <p key={label} className="text-sm">
              <span className="text-muted-foreground">{label}</span>{' '}
              <Link to={to} className="font-semibold text-indigo-700 hover:underline">
                {text}
              </Link>
            </p>
          ))}
          {contextRows(detail.context).length > 0 && (
            <>
              <h3 className="font-bold">{kmAdmin.alerts.labels.context}</h3>
              <DetailList rows={contextRows(detail.context)} />
            </>
          )}
          {detail.status === 'OPEN' && (
            <div className="flex justify-end">
              <Button
                size="small"
                variant="secondary"
                isLoading={isSaving}
                onClick={() => run(() => acknowledgeAlert(alertId), kmAdmin.alerts.acknowledged)}
              >
                {kmAdmin.alerts.acknowledge}
              </Button>
            </div>
          )}
          {canAct(detail.status) && (
            <form onSubmit={handleResolve} className="space-y-3">
              <Field
                as="textarea"
                id="resolve-note"
                label={kmAdmin.alerts.resolveNote}
                required
                rows={3}
                maxLength={500}
                value={note}
                onChange={setNote}
              />
              <p className="text-sm text-muted-foreground">{kmAdmin.alerts.resolveHint}</p>
              <div className="flex justify-end">
                <Button type="submit" size="small" disabled={!note.trim()} isLoading={isSaving}>
                  {kmAdmin.alerts.resolve}
                </Button>
              </div>
            </form>
          )}
          <h3 className="font-bold">{kmAdmin.alerts.labels.deliveries}</h3>
          {deliveryRows.length === 0 ? (
            <p className="text-sm text-muted-foreground">{kmAdmin.alerts.labels.noDeliveries}</p>
          ) : (
            <Table label={kmAdmin.alerts.labels.deliveries} columns={DELIVERY_COLUMNS}>
              {deliveryRows}
            </Table>
          )}
          <div className="flex justify-end">
            <Button size="small" variant="secondary" disabled={isSaving} onClick={onClose}>
              {km.common.close}
            </Button>
          </div>
        </div>
      )}
    </Modal>
  );
}
