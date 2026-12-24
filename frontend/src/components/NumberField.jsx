import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { toLatinDigits } from '../utils/playerId';

/**
 * Text field for an ID made of digits. It opens the number keyboard on phones and still accepts pasted text.
 * `onChange` receives the text with Latin digits, not the event.
 */
export default function NumberField({ id, label, error, disabled, onChange, ...inputProps }) {
  return (
    <Field data-invalid={Boolean(error)} data-disabled={disabled} className="gap-2">
      <FieldLabel htmlFor={id}>{label}</FieldLabel>
      <Input
        {...inputProps}
        id={id}
        type="text"
        inputMode="numeric"
        autoComplete="off"
        disabled={disabled}
        aria-invalid={Boolean(error)}
        aria-describedby={error ? `${id}-error` : undefined}
        onChange={(event) => onChange(toLatinDigits(event.target.value))}
      />
      {error && <FieldError id={`${id}-error`}>{error}</FieldError>}
    </Field>
  );
}
