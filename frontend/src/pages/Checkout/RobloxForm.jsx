import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import km from '../../locales/km';
import { isRobloxUsername } from '../../utils/playerId';

const TERMS_URL = 'https://www.roblox.com/info/terms';

/**
 * Roblox is sold as a gift card code, which works for every account. So the username is not looked up,
 * but the customer has to confirm the age and the terms first. The server checks both again.
 */
export default function RobloxForm({ initialPlayer, onConfirm }) {
  const [username, setUsername] = useState(initialPlayer?.playerId ?? '');
  const [isAgeConfirmed, setIsAgeConfirmed] = useState(false);
  const [hasTried, setHasTried] = useState(false);

  const isUsernameWrong = !isRobloxUsername(username);
  // Nothing is red before the first try, and a corrected field is not red any more.
  const errors = {
    username: hasTried && isUsernameWrong && km.roblox.usernameRule,
    age: hasTried && !isAgeConfirmed && km.roblox.ageRule,
  };

  const handleSubmit = (event) => {
    event.preventDefault();
    setHasTried(true);
    if (isUsernameWrong || !isAgeConfirmed) {
      // On a phone the wrong field can be out of sight. The focus also brings it back to the screen.
      event.currentTarget.elements[isUsernameWrong ? 'username' : 'age'].focus();
      return;
    }

    onConfirm({ name: username, playerId: username, ageVerified: true });
  };

  return (
    <form noValidate onSubmit={handleSubmit}>
      <FieldGroup className="gap-4">
        <Field data-invalid={Boolean(errors.username)} className="gap-2">
          <FieldLabel htmlFor="username">{km.roblox.username}</FieldLabel>
          <Input
            id="username"
            type="text"
            placeholder="Builder_KH"
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
            value={username}
            aria-invalid={Boolean(errors.username)}
            aria-describedby={errors.username ? 'username-error' : undefined}
            onChange={(event) => setUsername(event.target.value.trim())}
          />
          {errors.username && <FieldError id="username-error">{errors.username}</FieldError>}
        </Field>
        <FieldDescription>{km.roblox.hint}</FieldDescription>
        <Field data-invalid={Boolean(errors.age)} className="gap-2">
          <label className="flex items-start gap-3 text-sm">
            <input
              id="age"
              type="checkbox"
              checked={isAgeConfirmed}
              aria-invalid={Boolean(errors.age)}
              aria-describedby={errors.age ? 'age-error' : undefined}
              onChange={(event) => setIsAgeConfirmed(event.target.checked)}
              // The space below is for the error text, when the focus scrolls to this field.
              className="h-5 w-5 shrink-0 scroll-mb-40 accent-indigo-600"
            />
            <span>
              {km.roblox.ageConfirm}{' '}
              <a href={TERMS_URL} target="_blank" rel="noreferrer" className="font-semibold text-indigo-700 underline">
                {km.roblox.terms}
              </a>
              ។
            </span>
          </label>
          {errors.age && <FieldError id="age-error">{errors.age}</FieldError>}
        </Field>
        <Button type="submit" size="lg">
          {km.roblox.chooseCard}
        </Button>
      </FieldGroup>
    </form>
  );
}
