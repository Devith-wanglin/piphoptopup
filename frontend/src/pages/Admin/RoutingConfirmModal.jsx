import { useRef, useState } from 'react';
import { createRoutingDecision } from '../../api/admin/routing';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import DetailList from '../../components/DetailList';
import Field from '../../components/Field';
import Modal from '../../components/Modal';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatUsd } from '../../utils/format';

export default function RoutingConfirmModal({ order, candidate, onClose, onSubmitted }) {
  const [note, setNote] = useState('');
  const [isConfirmed, setIsConfirmed] = useState(false);
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);
  const busy = useRef(false);
  const { confirm, labels: routingLabels } = kmAdmin.routing;
  const consentRequired = candidate.delivery.requires_customer_consent === true;
  const canSubmit = isConfirmed && (!consentRequired || note.trim().length > 0) && !isSaving;

  const handleSubmit = async (event) => {
    event.preventDefault();

    if (busy.current || !canSubmit) {
      return;
    }

    busy.current = true;
    setIsSaving(true);
    setError(null);

    try {
      const payload = {
        supplier: candidate.supplier.code,
        package_supplier_mapping_id: candidate.mapping_id,
        confirmed: true,
      };

      if (consentRequired) {
        payload.customer_consent_note = note.trim();
      }

      onSubmitted(await createRoutingDecision(order.id, payload), candidate);
    } catch (saveError) {
      setError(saveError);
      setIsSaving(false);
      busy.current = false;
    }
  };

  return (
    <Modal title={confirm.title} isLocked={isSaving} onClose={onClose}>
      <p className="text-sm text-slate-600">{confirm.ownerNotice}</p>
      <Alert tone="warning">
        <p className="font-semibold">{confirm.summary(candidate.supplier.name, candidate.supplier_sku)}</p>
        <p>{confirm.irreversible}</p>
        <p>{confirm.revalidate}</p>
      </Alert>
      <DetailList
        rows={[
          [routingLabels.order, `${order.order_number} — ${order.package_name}`],
          [kmAdmin.routing.cost, `${formatUsd(candidate.cost_usd)} ${candidate.currency}`],
          [kmAdmin.routing.margin, formatUsd(candidate.expected_margin_usd)],
          [kmAdmin.routing.delivery, kmAdmin.routing.deliveryValues[candidate.delivery.notice_code]],
        ]}
      />
      <form onSubmit={handleSubmit} className="space-y-4">
        {consentRequired && (
          <div className="space-y-1">
            <Alert tone="warning">
              <p>{confirm.consentWarning}</p>
            </Alert>
            <Field
              as="textarea"
              id="routing-consent-note"
              label={confirm.consentLabel}
              required
              rows={3}
              maxLength={1000}
              value={note}
              onChange={setNote}
              disabled={isSaving}
            />
            <p className="text-sm text-slate-600">{confirm.consentHint}</p>
          </div>
        )}
        <div className="flex items-start gap-2">
          <input
            id="routing-confirm-check"
            type="checkbox"
            className="mt-1 size-4"
            checked={isConfirmed}
            onChange={(event) => setIsConfirmed(event.target.checked)}
            disabled={isSaving}
          />
          <label htmlFor="routing-confirm-check" className="text-sm font-medium">
            {confirm.checkbox}
          </label>
        </div>
        {error && <Alert>{getErrorMessage(error)}</Alert>}
        <div className="flex flex-wrap justify-end gap-3">
          <Button size="small" variant="secondary" disabled={isSaving} onClick={onClose}>
            {kmAdmin.common.cancel}
          </Button>
          <Button type="submit" size="small" disabled={!canSubmit} isLoading={isSaving}>
            {isSaving ? confirm.submitting : confirm.submit}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
