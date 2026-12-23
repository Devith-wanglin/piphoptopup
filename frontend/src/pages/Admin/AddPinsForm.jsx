import { useState } from 'react';
import { addPins } from '../../api/admin/pins';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import Field from '../../components/Field';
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
    return `Check line ${wrong.join(', ')}. A code has 8 to 40 letters, digits or dashes.`;
  }
  if (!lines.some(Boolean)) {
    return 'Enter at least one code.';
  }

  return lines.filter(Boolean).length > MAX_CODES ? `Add at most ${MAX_CODES} codes at a time.` : null;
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
    const found = { value: value ? null : 'Choose a value.', codes: findCodesError(lines) };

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
      <h2 className="font-bold">Add codes</h2>
      <form noValidate onSubmit={handleSubmit} className="space-y-4">
        <div className="max-w-48">
          <Field as="select" id="value" label="Value" value={value} error={errors.value} disabled={isSaving} onChange={setValue}>
            <option value="">Choose a value</option>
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
          label="Codes, one per line"
          rows={6}
          autoComplete="off"
          spellCheck={false}
          value={text}
          error={errors.codes}
          disabled={isSaving}
          onChange={setText}
        />
        <p className="text-sm text-slate-600">
          Codes are saved encrypted. After this, the panel only shows the last 4 characters.
        </p>
        {saveError && (
          <Alert>{Object.values(saveError.details ?? {})[0]?.[0] ?? getErrorMessage(saveError)}</Alert>
        )}
        <Button type="submit" size="small" isLoading={isSaving}>
          Add codes
        </Button>
      </form>
    </Card>
  );
}
