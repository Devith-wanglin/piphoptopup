import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { updateBalance } from '../../api/admin/suppliers';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Field from '../../components/Field';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatKhTime, formatUsd } from '../../utils/format';

/** One amount in USD of a supplier. `field` is its name in the API. */
function AmountForm({ supplier, field, savedValue, label, hint, savedText, onSaved }) {
  const [value, setValue] = useState(savedValue);
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      setValue((await updateBalance(supplier.code, { [field]: value }))[field]);
      onSaved(savedText);
    } catch (saveError) {
      setError(saveError);
    } finally {
      setIsSaving(false);
    }
  };

  const isRefused = Boolean(error?.details?.[field]);

  return (
    <form noValidate onSubmit={handleSubmit} className="space-y-2">
      <div className="flex flex-wrap items-end gap-3">
        <Field
          id={`${field}-${supplier.code}`}
          label={label}
          inputMode="decimal"
          autoComplete="off"
          value={value}
          disabled={isSaving}
          error={isRefused && kmAdmin.balance.limitRule}
          onChange={setValue}
        />
        <Button type="submit" size="small" variant="secondary" isLoading={isSaving} disabled={value === savedValue}>
          {kmAdmin.common.save}{' '}
          <span className="sr-only">
            {supplier.name} {label}
          </span>
        </Button>
      </div>
      <p className="text-sm text-muted-foreground">{hint}</p>
      {error && !isRefused && <Alert>{getErrorMessage(error)}</Alert>}
    </form>
  );
}

/**
 * Our money at a supplier, and the amount below which the owner gets a message. `onSaved` receives a text. A balance that is counted
 * (`is_counted`) comes from the owner, because the supplier cannot tell it.
 */
export default function SupplierBalance({ supplier, onSaved }) {
  const {
    balance_usd: balance,
    checked_at: checkedAt,
    low_balance_usd: limit,
    is_low: isLow,
    is_counted: isCounted,
  } = supplier.balance;

  return (
    <div className="space-y-3 rounded-xl border border-border p-3">
      <div>
        <p className="text-sm text-muted-foreground">{kmAdmin.balance.title}</p>
        <p className="flex flex-wrap items-center gap-3">
          <span className="text-2xl font-semibold tabular-nums">
            {balance === null ? kmAdmin.balance[isCounted ? 'notEntered' : 'unknown'] : formatUsd(balance)}
          </span>
          {balance !== null && (
            <Badge variant={isLow ? 'destructive' : 'success'}>{isLow ? kmAdmin.balance.low : kmAdmin.balance.enough}</Badge>
          )}
        </p>
        {checkedAt && <p className="text-sm text-muted-foreground">{kmAdmin.balance.checkedAt(formatKhTime(checkedAt))}</p>}
      </div>
      {isCounted && (
        <AmountForm
          key={balance}
          supplier={supplier}
          field="balance_usd"
          savedValue={balance ?? ''}
          label={kmAdmin.balance.current}
          hint={kmAdmin.balance.currentHint}
          savedText={kmAdmin.balance.currentSaved(supplier.name)}
          onSaved={onSaved}
        />
      )}
      <AmountForm
        supplier={supplier}
        field="low_balance_usd"
        savedValue={limit}
        label={kmAdmin.balance.limit}
        hint={kmAdmin.balance.limitHint}
        savedText={kmAdmin.balance.saved(supplier.name)}
        onSaved={onSaved}
      />
    </div>
  );
}
