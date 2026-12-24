import { useState } from 'react';
import { createPackage, updatePackage } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Field from '../../components/Field';
import Modal from '../../components/Modal';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { getGameName } from '../../utils/games';
import ProfitText from './ProfitText';

const toFormValues = (pkg) => ({
  name: pkg.name ?? '',
  primary_sku: pkg.primary_sku ?? '',
  backup_sku: pkg.backup_sku ?? '',
  cost_price: pkg.cost_price ?? '',
  sell_price_usd: pkg.sell_price_usd ?? '',
  badge_note: pkg.badge_note ?? '',
  is_active: pkg.is_active ?? true,
});

/**
 * Creates a package for `game`, or edits `pkg` when it has an ID.
 */
export default function PackageFormModal({ pkg, game, onSaved, onClose }) {
  const [values, setValues] = useState(() => toFormValues(pkg));
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const setValue = (name) => (value) => setValues((previous) => ({ ...previous, [name]: value }));

  const save = () => {
    if (!pkg.id) {
      return createPackage({ game_id: game.id, ...values });
    }

    // Only the changes are sent, so that an old page cannot undo what someone else has changed since.
    const before = toFormValues(pkg);

    return updatePackage(pkg.id, Object.fromEntries(Object.entries(values).filter(([name, value]) => value !== before[name])));
  };

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      onSaved(await save());
    } catch (saveError) {
      setError(saveError);
      setIsSaving(false);
    }
  };

  const fieldProps = (name) => ({
    id: name,
    value: values[name],
    error: error?.details[name] && kmAdmin.packages.rules[name],
    disabled: isSaving,
    autoComplete: 'off',
    onChange: setValue(name),
  });

  return (
    <Modal
      title={pkg.id ? `${kmAdmin.packages.edit} ${pkg.name}` : kmAdmin.packages.createFor(getGameName(game.slug))}
      isLocked={isSaving}
      onClose={onClose}
    >
      <form noValidate onSubmit={handleSubmit} className="space-y-4">
        <Field label={kmAdmin.packages.name} {...fieldProps('name')} />
        <div className="grid grid-cols-2 items-start gap-3">
          <Field label={kmAdmin.packages.costUsd} inputMode="decimal" placeholder="0.80" {...fieldProps('cost_price')} />
          <Field label={kmAdmin.packages.priceUsd} inputMode="decimal" placeholder="0.99" {...fieldProps('sell_price_usd')} />
        </div>
        <p className="text-sm text-slate-600">
          {kmAdmin.packages.profitPerSale} <ProfitText price={values.sell_price_usd} cost={values.cost_price} />
        </p>
        <div className="grid grid-cols-2 items-start gap-3">
          <Field label="Primary SKU" {...fieldProps('primary_sku')} />
          <Field label={kmAdmin.packages.backupSku} {...fieldProps('backup_sku')} />
        </div>
        {game.slug === 'roblox' && (
          <p className="text-sm text-slate-600">{kmAdmin.packages.robloxSku}</p>
        )}
        <Field
          label={kmAdmin.packages.badgeNote}
          placeholder={kmAdmin.packages.badgeNoteExample}
          {...fieldProps('badge_note')}
        />
        <label className="flex items-center gap-2 text-sm font-medium">
          <input
            type="checkbox"
            checked={values.is_active}
            disabled={isSaving}
            onChange={(event) => setValue('is_active')(event.target.checked)}
            className="h-5 w-5 accent-indigo-600"
          />
          {kmAdmin.packages.isActive}
        </label>
        {error && <Alert>{getErrorMessage(error)}</Alert>}
        <div className="flex justify-end gap-3">
          <Button size="small" variant="secondary" disabled={isSaving} onClick={onClose}>
            {kmAdmin.common.cancel}
          </Button>
          <Button type="submit" size="small" isLoading={isSaving}>
            {kmAdmin.common.save}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
