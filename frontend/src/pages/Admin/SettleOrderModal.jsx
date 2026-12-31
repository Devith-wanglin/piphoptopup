import { useState } from 'react';
import { updateOrderStatus } from '../../api/admin/orders';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Field from '../../components/Field';
import Modal from '../../components/Modal';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatPlayer } from '../../utils/playerId';
import { isBoughtCardSku } from '../../utils/robux';

const TEXTS = {
  completed: {
    title: kmAdmin.review.completedTitle,
    check: kmAdmin.review.completedCheck,
    confirm: kmAdmin.review.confirmCompleted,
  },
  failed: {
    title: kmAdmin.review.failedTitle,
    check: kmAdmin.review.failedCheck,
    confirm: kmAdmin.review.confirmFailed,
  },
};

export default function SettleOrderModal({ order, status, onSettled, onClose }) {
  const [note, setNote] = useState('');
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);
  const takesPin = status === 'completed' && order.delivery_type === 'pin_stock' && !isBoughtCardSku(order.primary_sku);
  // The supplier may have delivered it, so the log must say what the admin found there.
  const needsNote = order.failure_reason === 'delivery_unclear';

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      await updateOrderStatus(order.id, { status, note: note.trim() || null });
      onSettled(status);
    } catch (saveError) {
      setError(saveError);
      setIsSaving(false);
    }
  };

  return (
    <Modal title={TEXTS[status].title} isLocked={isSaving} onClose={onClose}>
      <p className="text-sm text-slate-600">
        {kmAdmin.review.order(
          order.order_number,
          order.package_name,
          formatPlayer({ name: order.player_name, playerId: order.player_id, zoneId: order.zone_id }),
        )}
      </p>
      <p>
        {takesPin ? kmAdmin.review.pinCheck : TEXTS[status].check}{' '}
        <strong>{kmAdmin.review.noUndo}</strong>
      </p>
      <form onSubmit={handleSubmit} className="space-y-4">
        <div className="space-y-1">
          <Field
            as="textarea"
            id="note"
            label={needsNote ? kmAdmin.review.noteUnclear : kmAdmin.review.note}
            required={needsNote}
            rows={3}
            maxLength={500}
            value={note}
            onChange={setNote}
          />
          <p className="text-sm text-slate-600">{kmAdmin.review.noteHint}</p>
        </div>
        {error && <Alert>{kmAdmin.review.errors[error.code] ?? getErrorMessage(error)}</Alert>}
        <div className="flex justify-end gap-3">
          <Button size="small" variant="secondary" disabled={isSaving} onClick={onClose}>
            {kmAdmin.common.cancel}
          </Button>
          <Button type="submit" size="small" disabled={needsNote && !note.trim()} isLoading={isSaving}>
            {TEXTS[status].confirm}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
