import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { setBalanceLimit } from '../../api/admin/suppliers';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Field from '../../components/Field';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatKhTime, formatUsd } from '../../utils/format';

/**
 * Our money at a supplier, and the amount below which the owner gets a message. `onSaved` receives a text.
 */
export default function SupplierBalance({ supplier, onSaved }) {
  const { balance_usd: balance, checked_at: checkedAt, low_balance_usd: savedLimit, is_low: isLow } = supplier.balance;
  const [limit, setLimit] = useState(savedLimit);
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      setLimit((await setBalanceLimit(supplier.code, limit)).low_balance_usd);
      onSaved(kmAdmin.balance.saved(supplier.name));
    } catch (saveError) {
      setError(saveError);
    } finally {
      setIsSaving(false);
    }
  };

  const isRefused = Boolean(error?.details?.low_balance_usd);

  return (
    <div className="space-y-3 rounded-xl border border-border p-3">
      <div>
        <p className="text-sm text-muted-foreground">{kmAdmin.balance.title}</p>
        <p className="flex flex-wrap items-center gap-3">
          <span className="text-2xl font-semibold tabular-nums">
            {balance === null ? kmAdmin.balance.unknown : formatUsd(balance)}
          </span>
          {balance !== null && (
            <Badge variant={isLow ? 'destructive' : 'success'}>{isLow ? kmAdmin.balance.low : kmAdmin.balance.enough}</Badge>
          )}
        </p>
        {checkedAt && <p className="text-sm text-muted-foreground">{kmAdmin.balance.checkedAt(formatKhTime(checkedAt))}</p>}
      </div>
      <form noValidate onSubmit={handleSubmit} className="space-y-2">
        <div className="flex flex-wrap items-end gap-3">
          <Field
            id={`limit-${supplier.code}`}
            label={kmAdmin.balance.limit}
            inputMode="decimal"
            autoComplete="off"
            value={limit}
            disabled={isSaving}
            error={isRefused && kmAdmin.balance.limitRule}
            onChange={setLimit}
          />
          <Button type="submit" size="small" variant="secondary" isLoading={isSaving} disabled={limit === savedLimit}>
            {kmAdmin.common.save} <span className="sr-only">{supplier.name}</span>
          </Button>
        </div>
        <p className="text-sm text-muted-foreground">{kmAdmin.balance.limitHint}</p>
        {error && !isRefused && <Alert>{getErrorMessage(error)}</Alert>}
      </form>
    </div>
  );
}
