import { LockIcon, MailIcon, UserIcon } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import { login, register } from '../../api/auth';
import IconInput from '../../components/IconInput';
import km from '../../locales/km';
import CtaButton from '../Checkout/CtaButton';
import ErrorAlert from '../Checkout/ErrorAlert';

/** Same rule as the server (API-CONTRACT.md, Section 2.8). It counts bytes, and a Khmer letter has 3 of them. */
const isPasswordValid = (password) => password.length >= 8 && new TextEncoder().encode(password).length <= 72;

/** Returns one message per wrong field, in the order of the fields. */
const validateAccount = ({ name, password, password_confirmation: passwordAgain }, isEmailValid, isRegister) => {
  const emailError = !isEmailValid && { email: km.account.emailRule };

  if (!isRegister) {
    return { ...emailError, ...(!password && { password: km.account.passwordMissing }) };
  }

  return {
    ...(!name.trim() && { name: km.account.nameRule }),
    ...emailError,
    ...(!isPasswordValid(password) && { password: km.account.passwordRule }),
    ...(passwordAgain !== password && { password_confirmation: km.account.passwordMismatch }),
  };
};

/** The server explains wrong fields in English, so only the names of the fields are used. */
const translateDetails = (details, isRegister) => ({
  ...(details.name && { name: km.account.nameRule }),
  // The browser has checked how the address is written, so a new account can only fail because the address is taken.
  ...(details.email && { email: isRegister ? km.account.emailTaken : km.account.emailRule }),
  ...(details.password && { password: km.account.passwordRule }),
});

function TextField({ id, label, error, onChange, ...inputProps }) {
  return (
    <Field data-invalid={Boolean(error)} className="gap-2">
      <FieldLabel htmlFor={id}>{label}</FieldLabel>
      <IconInput
        {...inputProps}
        id={id}
        required
        maxLength={255}
        aria-invalid={Boolean(error)}
        aria-describedby={error ? `${id}-error` : undefined}
        onChange={(event) => onChange(id, event.target.value)}
      />
      {error && <FieldError id={`${id}-error`}>{error}</FieldError>}
    </Field>
  );
}

/**
 * Login and registration in one form. What was typed stays when the customer changes from one to the other.
 */
export default function AccountForm({ onSuccess }) {
  const [isRegister, setIsRegister] = useState(false);
  const [account, setAccount] = useState({ name: '', email: '', password: '', password_confirmation: '' });
  const [fieldErrors, setFieldErrors] = useState({});
  const [error, setError] = useState(null);
  const [isSending, setIsSending] = useState(false);

  const handleChange = (field, text) => {
    setAccount((previous) => ({ ...previous, [field]: text }));
    setFieldErrors((previous) => ({ ...previous, [field]: undefined }));
  };

  const handleModeChange = () => {
    setIsRegister(!isRegister);
    setFieldErrors({});
    setError(null);
  };

  const handleSubmit = async (event) => {
    event.preventDefault();
    const { elements } = event.currentTarget;
    const showFieldErrors = (errors) => {
      setFieldErrors(errors);
      elements[Object.keys(errors)[0]]?.focus();

      return Object.keys(errors).length > 0;
    };

    setError(null);
    if (showFieldErrors(validateAccount(account, elements.email.validity.valid, isRegister))) {
      return;
    }

    setIsSending(true);
    try {
      await (isRegister ? register(account) : login({ email: account.email, password: account.password }));
      onSuccess();
    } catch (sendError) {
      setIsSending(false);
      if (!showFieldErrors(translateDetails(sendError.details, isRegister))) {
        setError(sendError);
      }
    }
  };

  const fieldProps = (id) => ({ id, value: account[id], error: fieldErrors[id], onChange: handleChange });

  return (
    <>
      <h2 className="text-lg font-semibold">{isRegister ? km.account.register : km.account.login}</h2>
      <form noValidate onSubmit={handleSubmit}>
        <FieldGroup className="gap-4">
          <FieldDescription>{km.account.optional}</FieldDescription>
          {isRegister && (
            <TextField {...fieldProps('name')} icon={UserIcon} label={km.account.name} type="text" autoComplete="name" />
          )}
          <TextField
            {...fieldProps('email')}
            icon={MailIcon}
            label={km.account.email}
            type="email"
            autoComplete={isRegister ? 'email' : 'username'}
          />
          <TextField
            {...fieldProps('password')}
            icon={LockIcon}
            label={km.account.password}
            type="password"
            autoComplete={isRegister ? 'new-password' : 'current-password'}
          />
          {isRegister && (
            <TextField
              {...fieldProps('password_confirmation')}
              icon={LockIcon}
              label={km.account.passwordAgain}
              type="password"
              autoComplete="new-password"
            />
          )}
          {error && <ErrorAlert error={error} />}
          <CtaButton type="submit" isLoading={isSending}>
            {isSending && (isRegister ? km.account.registering : km.account.loggingIn)}
            {!isSending && (isRegister ? km.account.register : km.account.login)}
          </CtaButton>
        </FieldGroup>
      </form>
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm text-muted-foreground">
        <p>{isRegister ? km.account.hasAccount : km.account.noAccount}</p>
        <Button variant="outline" size="md" disabled={isSending} onClick={handleModeChange} className="text-foreground">
          {isRegister ? km.account.login : km.account.register}
        </Button>
      </div>
    </>
  );
}
