import { AtSignIcon } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Field, FieldError } from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import IconInput from '../../../components/IconInput';
import km from '../../../locales/km';
import { isRobloxUsername } from '../../../utils/playerId';
import ErrorAlert from '../ErrorAlert';
import AccountCard from './AccountCard';

/**
 * Finds the account of a username. `id` is for the field, whose label is outside. `children` come below the field.
 * `isInstant` says that only adults with a checked age can get these Robux.
 */
export default function AccountCheck({ id, lookup, isInstant = true, children }) {
  const { username, account, isUsernameWrong, error, isChecking, changeUsername, check } = lookup;
  const accountRef = useRef(null);
  const hasAsked = useRef(false);

  // The found account gets the focus. This closes the keyboard of a phone, which would hide the account, and a screen
  // reader reads it.
  useEffect(() => {
    if (hasAsked.current && !isChecking) {
      hasAsked.current = false;
      accountRef.current?.focus();
    }
  }, [isChecking]);

  const handleSubmit = (event) => {
    event.preventDefault();
    if (isRobloxUsername(username)) {
      hasAsked.current = true;
    } else {
      event.currentTarget.elements[id].focus();
    }
    check();
  };

  return (
    <>
      <form noValidate onSubmit={handleSubmit}>
        <Field data-invalid={isUsernameWrong} className="gap-2">
          <div className="flex gap-2">
            <div className="min-w-0 flex-1">
              <IconInput
                id={id}
                icon={AtSignIcon}
                type="text"
                placeholder="CoolKid123..."
                autoComplete="off"
                autoCapitalize="none"
                enterKeyHint="search"
                spellCheck={false}
                value={username}
                readOnly={isChecking}
                aria-invalid={isUsernameWrong}
                aria-describedby={isUsernameWrong ? `${id}-error` : undefined}
                onChange={(event) => changeUsername(event.target.value)}
              />
            </div>
            <Button type="submit" variant="cta" size="lg" disabled={isChecking} className="px-5">
              {isChecking && <Spinner aria-hidden="true" />}
              {km.robloxAccount.check}
            </Button>
          </div>
          {isUsernameWrong && <FieldError id={`${id}-error`}>{km.roblox.usernameRule}</FieldError>}
        </Field>
        <p role="status" className="sr-only">
          {isChecking && km.player.checking}
        </p>
      </form>
      {error && <ErrorAlert error={error} />}
      {children}
      {account && <AccountCard ref={accountRef} account={account} isInstant={isInstant} />}
    </>
  );
}
