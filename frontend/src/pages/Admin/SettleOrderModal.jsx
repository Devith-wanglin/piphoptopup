import { useState } from 'react';
import { updateOrderStatus } from '../../api/admin/orders';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Field from '../../components/Field';
import Modal from '../../components/Modal';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatPlayerId } from '../../utils/playerId';

const TEXTS = {
  completed: {
    title: 'Mark this order as completed?',
    check: 'Only continue when the customer has received the top-up. The profit counts for today (UTC).',
  },
  failed: {
    title: 'Mark this order as failed?',
    check: 'Only continue when the customer has the money back. The customer will see that the order failed.',
  },
};

const ERRORS = {
  VALIDATION_FAILED: 'This order is no longer in manual review. Close this window and refresh the order.',
  PIN_OUT_OF_STOCK: 'There is no PIN with this value in the stock. Add codes on the Roblox PINs page first.',
};

const PIN_CHECK = 'The customer gets a PIN from the stock and sees it on the order page. The profit counts for today (UTC).';

export default function SettleOrderModal({ order, status, onSettled, onClose }) {
  const [note, setNote] = useState('');
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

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
        {order.order_number}: {order.package_name} for {order.player_name},{' '}
        {formatPlayerId(order.player_id, order.zone_id)}
      </p>
      <p>
        {order.game === 'roblox' && status === 'completed' ? PIN_CHECK : TEXTS[status].check} <strong>You cannot undo this.</strong>
      </p>
      <form onSubmit={handleSubmit} className="space-y-4">
        <div className="space-y-1">
          <Field as="textarea" id="note" label="Note (optional)" rows={3} maxLength={500} value={note} onChange={setNote} />
          <p className="text-sm text-slate-600">The note is only saved in the server log. This panel does not show it.</p>
        </div>
        {error && <Alert>{ERRORS[error.code] ?? getErrorMessage(error)}</Alert>}
        <div className="flex justify-end gap-3">
          <Button size="small" variant="secondary" disabled={isSaving} onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" size="small" isLoading={isSaving}>
            {status === 'completed' ? 'Yes, mark completed' : 'Yes, mark failed'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
