import { AtSignIcon } from 'lucide-react';
import { useState } from 'react';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import IconInput from '../../../components/IconInput';
import km from '../../../locales/km';
import { isRobloxUsername } from '../../../utils/playerId';
import CtaButton from '../CtaButton';
import RegionNotice from '../RegionNotice';
import AgeField from './AgeField';

/**
 * The username is not looked up here, because a gift card works for every account.
 */
export default function GiftCardForm({ game, initialPlayer, onConfirm }) {
  const [username, setUsername] = useState(initialPlayer?.playerId ?? '');
  const [isAgeConfirmed, setIsAgeConfirmed] = useState(false);
  const [hasTried, setHasTried] = useState(false);

  const isUsernameWrong = !isRobloxUsername(username);
  // Nothing is red before the first try, and a corrected field is not red any more.
  const hasUsernameError = hasTried && isUsernameWrong;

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
    <>
      {game.region_notice && <RegionNotice game={game} />}
      <form noValidate onSubmit={handleSubmit} className="animate-rise">
        <FieldGroup className="gap-4">
          <Field data-invalid={hasUsernameError} className="gap-2">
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
              aria-invalid={hasUsernameError}
              aria-describedby={hasUsernameError ? 'username-error' : undefined}
              onChange={(event) => setUsername(event.target.value.trim())}
            />
            {hasUsernameError && <FieldError id="username-error">{km.roblox.usernameRule}</FieldError>}
          </Field>
          <FieldDescription>
            {km.roblox.codeHint} {km.roblox.passwordHint}
          </FieldDescription>
          <AgeField
            minAge={16}
            isConfirmed={isAgeConfirmed}
            hasError={hasTried && !isAgeConfirmed}
            onChange={setIsAgeConfirmed}
          />
          <CtaButton type="submit">{km.roblox.chooseCard}</CtaButton>
        </FieldGroup>
      </form>
    </>
  );
}
