import { useState } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { getLoginOptions, login } from '../../api/admin/auth';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import Field from '../../components/Field';
import useAdminSession from '../../hooks/useAdminSession';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import { saveAdminSession } from '../../utils/adminSession';
import { getErrorMessage } from '../../utils/errorMessages';

export default function LoginPage() {
  const session = useAdminSession();
  const { state } = useLocation();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [twoFactorCode, setTwoFactorCode] = useState('');
  const [isRemembered, setIsRemembered] = useState(true);
  const { data: options, isLoading: isLoadingOptions } = useFetch(getLoginOptions);
  const [error, setError] = useState(null);
  const [isLoggingIn, setIsLoggingIn] = useState(false);

  // Also runs after a successful login, because saving the session renders this page again.
  if (session) {
    return <Navigate to={state?.from ?? '/admin/orders'} replace />;
  }

  // After a failed login, it may be another admin, who is not trusted on this device.
  const isTrusted = options?.two_factor === 'trusted_device' && !error;
  // The field waits for the answer, so that it does not appear and vanish again in mock mode. When the request or an
  // early login fails, the page asks for the code to be safe.
  const isCodeShown = (!isLoadingOptions || Boolean(error)) && options?.two_factor !== 'off';

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsLoggingIn(true);
    setError(null);
    try {
      const credentials = { email, password };

      if (twoFactorCode.trim() !== '') {
        credentials.two_factor_code = twoFactorCode.trim();
        credentials.remember_device = !isTrusted && isRemembered;
      }

      saveAdminSession(await login(credentials));
    } catch (loginError) {
      setError(loginError);
      setIsLoggingIn(false);
    }
  };

  return (
    <main className="mx-auto max-w-sm px-4 py-12">
      <Card>
        <h1 className="text-xl font-bold">Piphoptopup Admin</h1>
        <form onSubmit={handleSubmit} className="space-y-4">
          <Field
            id="email"
            label={kmAdmin.login.email}
            type="email"
            autoComplete="username"
            required
            value={email}
            onChange={setEmail}
          />
          <Field
            id="password"
            label={kmAdmin.login.password}
            type="password"
            autoComplete="current-password"
            required
            value={password}
            onChange={setPassword}
          />
          {isCodeShown && (
            <div className="space-y-1">
              <Field
                id="two_factor_code"
                label={isTrusted ? kmAdmin.login.trustedLabel : kmAdmin.login.twoFactorLabel}
                inputMode="numeric"
                autoComplete="one-time-code"
                maxLength={6}
                value={twoFactorCode}
                onChange={setTwoFactorCode}
              />
              <p className="text-sm text-slate-600">
                {isTrusted ? kmAdmin.login.trustedHint : kmAdmin.login.twoFactorHint}
              </p>
              {!isTrusted && (
                <label className="flex min-h-11 items-center gap-2 text-sm font-medium">
                  <input
                    type="checkbox"
                    className="size-4 shrink-0"
                    checked={isRemembered}
                    onChange={(event) => setIsRemembered(event.target.checked)}
                  />
                  {kmAdmin.login.rememberDevice}
                </label>
              )}
            </div>
          )}
          {error && <Alert>{getErrorMessage(error)}</Alert>}
          <Button type="submit" isLoading={isLoggingIn}>
            {isLoggingIn ? kmAdmin.login.submitting : kmAdmin.login.submit}
          </Button>
        </form>
      </Card>
    </main>
  );
}
