import { useState } from 'react';
import { resolvePaymentMismatch } from '../../api/admin/orders';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import Field from '../../components/Field';
import { getErrorMessage } from '../../utils/errorMessages';

/**
 * An order for which we received a wrong amount of money. The history stays visible after it was settled.
 */
export default function PaymentMismatch({ order, onResolved }) {
  const [note, setNote] = useState('');
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const history = <p className="whitespace-pre-line break-words">{order.payment_mismatch_notes}</p>;

  if (!order.payment_mismatch_flag) {
    return (
      <Card>
        <h2 className="font-bold">Payment problem (settled)</h2>
        <div className="text-sm text-slate-600">{history}</div>
      </Card>
    );
  }

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      await resolvePaymentMismatch(order.id, note.trim());
      onResolved();
    } catch (saveError) {
      setError(saveError);
      setIsSaving(false);
    }
  };

  return (
    <Alert tone="warning">
      <p className="font-semibold">We received a wrong amount of money for this order.</p>
      {history}
      <p>
        Compare the payments below with the Bakong account. Refund what the customer paid too much, then write down here
        what you did. The app does not move any money.
      </p>
      <form onSubmit={handleSubmit} className="space-y-3">
        <Field
          as="textarea"
          id="mismatch-note"
          label="What did you do?"
          rows={2}
          maxLength={500}
          disabled={isSaving}
          value={note}
          onChange={setNote}
        />
        {error && (
          <p className="font-semibold text-red-700">
            {error.code === 'VALIDATION_FAILED'
              ? 'Someone has already settled this. Refresh the order.'
              : getErrorMessage(error)}
          </p>
        )}
        <Button type="submit" size="small" disabled={!note.trim()} isLoading={isSaving}>
          Mark payment problem as settled
        </Button>
      </form>
    </Alert>
  );
}
