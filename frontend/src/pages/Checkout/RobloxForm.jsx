import { AtSignIcon } from 'lucide-react';
import { useState } from 'react';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import IconInput from '../../components/IconInput';
import km from '../../locales/km';
import { isRobloxUsername } from '../../utils/playerId';
import CheckboxCard from './CheckboxCard';
import CtaButton from './CtaButton';

const TERMS_URL = 'https://www.roblox.com/info/terms';

/**
 * The username is not looked up here. A gift card works for every account, and for Robux the server checks the name when
 * the order is created. The customer has to confirm the age and the terms first. The server checks both again.
 */
export default function RobloxForm({ game, initialPlayer, onConfirm }) {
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
    <form noValidate onSubmit={handleSubmit} className="animate-rise">
      <FieldGroup className="gap-4">
        <Field data-invalid={Boolean(errors.username)} className="gap-2">
          <FieldLabel htmlFor="username">{km.roblox.username}</FieldLabel>
          <IconInput
            id="username"
            icon={AtSignIcon}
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
          {game.delivery_types.includes('pin_stock') && km.roblox.codeHint} {km.roblox.passwordHint}
        </FieldDescription>
        <Field data-invalid={Boolean(errors.age)} className="gap-2">
          <CheckboxCard
            id="age"
            checked={isAgeConfirmed}
            aria-invalid={Boolean(errors.age)}
            aria-describedby={errors.age ? 'age-error' : undefined}
            onCheckedChange={setIsAgeConfirmed}
          >
            {km.roblox.ageConfirm}{' '}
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
          {errors.age && <FieldError id="age-error">{errors.age}</FieldError>}
        </Field>
        <CtaButton type="submit">
          {game.delivery_types.includes('api_direct') ? km.packages.choose : km.roblox.chooseCard}
        </CtaButton>
      </FieldGroup>
    </form>
  );
}
