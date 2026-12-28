import { useState } from 'react';
import { updateMapping } from '../../api/admin/suppliers';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import DetailList from '../../components/DetailList';
import Field from '../../components/Field';
import Modal from '../../components/Modal';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { getMappingState, MAPPING_STATES } from '../../utils/mappings';

/**
 * The admin compares the package with the product. The SKU goes back with the answer, so the server notices when somebody
 * has changed it in the meantime.
 */
export default function MappingModal({ mapping, onSaved, onClose }) {
  const [state, setState] = useState(mapping.state);
  const [region, setRegion] = useState(mapping.region ?? '');
  const [note, setNote] = useState(mapping.note ?? '');
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsSaving(true);
    setError(null);
    try {
      onSaved(
        await updateMapping(mapping.id, {
          state,
          primary_sku: mapping.package.primary_sku,
          region: region.trim() || null,
          note: note.trim() || null,
        }),
      );
    } catch (saveError) {
      setError(saveError);
      setIsSaving(false);
    }
  };

  return (
    <Modal title={kmAdmin.suppliers.checkTitle} isLocked={isSaving} onClose={onClose}>
      <DetailList
        rows={[
          [km.fields.package, mapping.package.name],
          ['SKU', mapping.package.primary_sku],
          [kmAdmin.suppliers.product, mapping.product_code],
          [kmAdmin.suppliers.amount, mapping.is_shared_pool && `${mapping.pool_units} Robux`],
        ]}
      />
      {mapping.is_shared_pool && <p className="text-sm text-muted-foreground">{kmAdmin.suppliers.poolHint}</p>}
      <form onSubmit={handleSubmit} className="space-y-4">
        <Field as="select" id="mapping-new-state" label={kmAdmin.common.status} value={state} onChange={setState}>
          {MAPPING_STATES.map((name) => (
            <option key={name} value={name}>
              {getMappingState(name).label}
            </option>
          ))}
        </Field>
        <Field id="mapping-region" label={kmAdmin.suppliers.region} maxLength={50} value={region} onChange={setRegion} />
        <Field as="textarea" id="mapping-note" label={kmAdmin.suppliers.note} rows={3} maxLength={500} value={note} onChange={setNote} />
        {error && <Alert>{kmAdmin.suppliers.errors[error.code] ?? getErrorMessage(error)}</Alert>}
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
