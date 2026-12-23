import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { isRobloxUsername } from '../../utils/playerId';

const TERMS_URL = 'https://www.roblox.com/info/terms';

/**
 * Roblox is sold as a gift card code, which works for every account. So the username is not looked up,
 * but the customer has to confirm the age and the terms first. The server checks both again.
 */
export default function RobloxForm({ initialPlayer, onConfirm }) {
  const [username, setUsername] = useState(initialPlayer?.playerId ?? '');
  const [isAgeConfirmed, setIsAgeConfirmed] = useState(false);
  const [errors, setErrors] = useState({});

  const handleSubmit = (event) => {
    event.preventDefault();
    const found = {
      ...(!isRobloxUsername(username) && {
        username: 'Enter your Roblox username: 3 to 20 letters, digits or one underscore.',
      }),
      ...(!isAgeConfirmed && { age: 'You must be 16 or older and accept the terms to buy this gift card.' }),
    };

    setErrors(found);
    if (Object.keys(found).length === 0) {
      onConfirm({ name: username, playerId: username, ageVerified: true });
    }
  };

  return (
    <form noValidate onSubmit={handleSubmit}>
      <FieldGroup className="gap-4">
        <Field data-invalid={Boolean(errors.username)} className="gap-2">
          <FieldLabel htmlFor="username">Roblox username</FieldLabel>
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
        <FieldDescription>
          You get a gift card code on this page after you pay. We never ask for your Roblox password.
        </FieldDescription>
        <Field data-invalid={Boolean(errors.age)} className="gap-2">
          <label className="flex items-start gap-3 text-sm">
            <input
              type="checkbox"
              checked={isAgeConfirmed}
              aria-invalid={Boolean(errors.age)}
              aria-describedby={errors.age ? 'age-error' : undefined}
              onChange={(event) => setIsAgeConfirmed(event.target.checked)}
              className="h-5 w-5 shrink-0 accent-indigo-600"
            />
            <span>
              I am 16 or older and I accept the{' '}
              <a href={TERMS_URL} target="_blank" rel="noreferrer" className="font-semibold text-indigo-700 underline">
                Roblox Terms of Use
              </a>
              .
            </span>
          </label>
          {errors.age && <FieldError id="age-error">{errors.age}</FieldError>}
        </Field>
        <Button type="submit" size="lg">
          Choose a gift card
        </Button>
      </FieldGroup>
    </form>
  );
}
