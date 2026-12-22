import Field from './Field';

/**
 * Text field for an ID made of digits. It opens the number keyboard on phones and still accepts pasted text.
 */
export default function NumberField({ ...fieldProps }) {
  return <Field {...fieldProps} type="text" inputMode="numeric" autoComplete="off" />;
}
