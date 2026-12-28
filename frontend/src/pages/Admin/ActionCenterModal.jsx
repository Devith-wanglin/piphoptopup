import { useCallback, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  acknowledgeActionCenterIssue,
  addActionCenterNote,
  getActionCenterIssue,
  resolveActionCenterIssue,
} from '../../api/admin/actionCenter';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import DetailList from '../../components/DetailList';
import Field from '../../components/Field';
import FetchStatus from '../../components/FetchStatus';
import Modal from '../../components/Modal';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { contextRows, formatAge, getItemType, getTimelineKind } from '../../utils/actionCenter';
import { linksOf } from '../../utils/alerts';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatKhTime } from '../../utils/format';
import { IssueSeverityBadge, IssueStatusBadge } from './ActionCenterBadges';
import SupplierRoutingPanel from './SupplierRoutingPanel';

const canAct = (status) => status === 'OPEN' || status === 'ACKNOWLEDGED';

export default function ActionCenterModal({ issueId, onChanged, onClose }) {
  const load = useCallback(() => getActionCenterIssue(issueId), [issueId]);
  const { data: fetched, error: loadError, isLoading, reload } = useFetch(load);
  const [updated, setUpdated] = useState(null);
  const [noteBody, setNoteBody] = useState('');
  const [resolveNote, setResolveNote] = useState('');
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [isSaving, setIsSaving] = useState(false);
  const [isRoutingOpen, setIsRoutingOpen] = useState(false);
  const detail = updated ?? fetched;

  const run = async (action, message, after) => {
    setIsSaving(true);
    setError(null);
    try {
      setUpdated(await action());
      setNotice(message);
      after?.();
      onChanged(message);
    } catch (actionError) {
      setError(actionError);
    } finally {
      setIsSaving(false);
    }
  };

  const handleNote = (event) => {
    event.preventDefault();
    run(() => addActionCenterNote(issueId, noteBody.trim()), kmAdmin.actionCenter.noteAdded, () => setNoteBody(''));
  };

  const handleResolve = (event) => {
    event.preventDefault();
    run(() => resolveActionCenterIssue(issueId, resolveNote.trim()), kmAdmin.actionCenter.resolved, () => setResolveNote(''));
  };

  const timeline = [...(detail?.timeline ?? [])].sort((first, second) => Date.parse(first.created_at) - Date.parse(second.created_at));
  const active = detail ? canAct(detail.status) : false;
  const rows = detail ? contextRows(detail.context) : [];

  return (
    <Modal title={kmAdmin.actionCenter.detailTitle} isLocked={isSaving} onClose={onClose}>
      {!detail && loadError && (
        <Alert>
          <p>{kmAdmin.actionCenter.errors[loadError.code] ?? getErrorMessage(loadError)}</p>
          <Button size="small" variant="secondary" onClick={reload}>
            {km.common.tryAgain}
          </Button>
        </Alert>
      )}
      {!detail && !loadError && <FetchStatus isLoading={isLoading} error={null} onRetry={reload} />}
      {detail && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-base font-bold">{detail.title}</h3>
            <IssueSeverityBadge severity={detail.severity} />
            <IssueStatusBadge status={detail.status} />
            <span className="text-xs font-medium text-muted-foreground">{getItemType(detail.item_type)}</span>
          </div>
          {notice && <Alert tone="success">{notice}</Alert>}
          {error && <Alert>{kmAdmin.actionCenter.errors[error.code] ?? getErrorMessage(error)}</Alert>}
          {detail.description && <p className="text-sm">{detail.description}</p>}
          {detail.next_step && (
            <section className="space-y-1 rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-sm">
              <h4 className="font-semibold">{kmAdmin.actionCenter.labels.nextStep}</h4>
              <p>{detail.next_step}</p>
            </section>
          )}
          <DetailList
            rows={[
              [kmAdmin.actionCenter.labels.detectedAt, formatKhTime(detail.detected_at)],
              [kmAdmin.actionCenter.columns.age, formatAge(detail.age_minutes)],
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
          {rows.length > 0 && (
            <>
              <h3 className="font-bold">{kmAdmin.alerts.labels.context}</h3>
              <DetailList rows={rows} />
            </>
          )}
          {detail.item_type === 'order' && detail.order?.id && ['processing', 'manual_review'].includes(detail.order.status) && (
            <div className="space-y-2">
              <Button size="small" variant="secondary" onClick={() => setIsRoutingOpen((previous) => !previous)}>
                {isRoutingOpen ? kmAdmin.routing.close : kmAdmin.routing.open}
              </Button>
              {isRoutingOpen && <SupplierRoutingPanel orderId={detail.order.id} onChanged={onChanged} />}
            </div>
          )}
          {detail.status === 'OPEN' && (
            <div className="flex justify-end">
              <Button
                size="small"
                variant="secondary"
                isLoading={isSaving}
                onClick={() => run(() => acknowledgeActionCenterIssue(issueId), kmAdmin.actionCenter.acknowledged)}
              >
                {kmAdmin.actionCenter.acknowledge}
              </Button>
            </div>
          )}
          {active && (
            <form onSubmit={handleResolve} className="space-y-3">
              <Field
                as="textarea"
                id="resolve-note"
                label={kmAdmin.actionCenter.resolveNote}
                required
                rows={3}
                maxLength={500}
                value={resolveNote}
                onChange={setResolveNote}
              />
              <p className="text-sm text-muted-foreground">{kmAdmin.actionCenter.resolveHint}</p>
              <div className="flex justify-end">
                <Button type="submit" size="small" disabled={!resolveNote.trim()} isLoading={isSaving}>
                  {kmAdmin.actionCenter.resolve}
                </Button>
              </div>
            </form>
          )}
          {active && (
            <form onSubmit={handleNote} className="space-y-2">
              <Field
                as="textarea"
                id="issue-note"
                label={kmAdmin.actionCenter.labels.noteLabel}
                required
                rows={3}
                maxLength={2000}
                value={noteBody}
                onChange={setNoteBody}
              />
              <div className="flex justify-end">
                <Button type="submit" size="small" variant="secondary" disabled={!noteBody.trim()} isLoading={isSaving}>
                  {kmAdmin.actionCenter.labels.addNote}
                </Button>
              </div>
            </form>
          )}
          <h3 className="font-bold">{kmAdmin.actionCenter.labels.timeline}</h3>
          {timeline.length === 0 ? (
            <p className="text-sm text-muted-foreground">{kmAdmin.actionCenter.labels.noTimeline}</p>
          ) : (
            <div className="max-h-[60vh] overflow-y-auto">
              <ol aria-label={kmAdmin.actionCenter.labels.timeline} className="space-y-2 text-sm">
                {timeline.map((entry) => (
                  <li key={entry.id} className="rounded-xl border border-slate-200 p-3">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="font-semibold">{getTimelineKind(entry.kind)}</span>
                      <span>{entry.actor}</span>
                      <span className="text-muted-foreground">{formatKhTime(entry.created_at)}</span>
                    </div>
                    {entry.body && <p className="mt-1 break-words">{entry.body}</p>}
                  </li>
                ))}
              </ol>
            </div>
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
