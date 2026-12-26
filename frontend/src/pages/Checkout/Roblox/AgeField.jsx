import { Field, FieldError } from '@/components/ui/field';
import km from '../../../locales/km';
import CheckboxCard from '../CheckboxCard';

const TERMS_URL = 'https://www.roblox.com/info/terms';

/** Every buyer of a Roblox product confirms the age and the terms. The server checks this again. */
export default function AgeField({ minAge, isConfirmed, hasError, onChange }) {
  return (
    <Field data-invalid={hasError} className="gap-2">
      <CheckboxCard
        id="age"
        checked={isConfirmed}
        aria-invalid={hasError}
        aria-describedby={hasError ? 'age-error' : undefined}
        onCheckedChange={onChange}
      >
        {km.roblox.ageConfirm(minAge)}{' '}
        <a
          href={TERMS_URL}
          target="_blank"
          rel="noreferrer"
          className="rounded-sm font-semibold text-accent-foreground underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        >
          {km.roblox.terms}
        </a>
        ។
      </CheckboxCard>
      {hasError && <FieldError id="age-error">{km.roblox.ageRule(minAge)}</FieldError>}
    </Field>
  );
}
