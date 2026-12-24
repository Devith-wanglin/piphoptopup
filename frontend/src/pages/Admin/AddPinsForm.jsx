import { useState } from 'react';
import { addPins } from '../../api/admin/pins';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import Field from '../../components/Field';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';

const MAX_CODES = 500;

// Same rule as the server (API-CONTRACT.md, Section 5.8).
const CODE = /^[A-Za-z0-9-]{8,40}$/;

/**
 * Empty lines are allowed, so the line numbers in the message are those of the text and not of the list.
 */
const findCodesError = (lines) => {
  const wrong = lines.flatMap((line, index) => (line && !CODE.test(line) ? [index + 1] : []));

  if (wrong.length > 0) {
    return kmAdmin.pins.linesRule(wrong.join(', '));
  }
  if (!lines.some(Boolean)) {
    return kmAdmin.pins.emptyRule;
  }

  return lines.filter(Boolean).length > MAX_CODES ? kmAdmin.pins.maxRule(MAX_CODES) : null;
};

/**
 * There is no preselected value, because a $5 code sold as a $25 card cannot be corrected later.
 */
export default function AddPinsForm({ values, onAdded }) {
  const [value, setValue] = useState('');
  const [text, setText] = useState('');
  const [errors, setErrors] = useState({});
  const [saveError, setSaveError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);

  const handleSubmit = async (event) => {
    event.preventDefault();
    const lines = text.split('\n').map((line) => line.trim());
    const found = { value: value ? null : kmAdmin.pins.valueRule, codes: findCodesError(lines) };

    setErrors(found);
    setSaveError(null);
    if (found.value || found.codes) {
      return;
    }

    setIsSaving(true);
    try {
      const result = await addPins({ value_usd: Number(value), codes: lines.filter(Boolean) });
      onAdded({ ...result, value });
    } catch (error) {
      setSaveError(error);
      setIsSaving(false);
    }
  };

  return (
    <Card>
      <h2 className="font-bold">{kmAdmin.pins.add}</h2>
      <form noValidate onSubmit={handleSubmit} className="space-y-4">
        <div className="max-w-48">
          <Field
            as="select"
            id="value"
            label={kmAdmin.pins.value}
            value={value}
            error={errors.value}
            disabled={isSaving}
            onChange={setValue}
          >
            <option value="">{kmAdmin.pins.chooseValue}</option>
            {values.map((usd) => (
              <option key={usd} value={usd}>
                ${usd}
              </option>
            ))}
          </Field>
        </div>
        <Field
          as="textarea"
          id="codes"
          label={kmAdmin.pins.codes}
          rows={6}
          autoComplete="off"
          spellCheck={false}
          value={text}
          error={errors.codes}
          disabled={isSaving}
          onChange={setText}
        />
        <p className="text-sm text-slate-600">{kmAdmin.pins.encrypted}</p>
        {saveError && (
          <Alert>{saveError.details.value_usd ? kmAdmin.pins.valueGone : getErrorMessage(saveError)}</Alert>
        )}
        <Button type="submit" size="small" isLoading={isSaving}>
          {kmAdmin.pins.add}
        </Button>
      </form>
    </Card>
  );
}
