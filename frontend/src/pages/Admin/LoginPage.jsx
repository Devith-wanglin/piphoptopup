import { useState } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { login } from '../../api/admin/auth';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import Field from '../../components/Field';
import useAdminSession from '../../hooks/useAdminSession';
import kmAdmin from '../../locales/kmAdmin';
import { saveAdminSession } from '../../utils/adminSession';
import { getErrorMessage } from '../../utils/errorMessages';

export default function LoginPage() {
  const session = useAdminSession();
  const { state } = useLocation();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [twoFactorCode, setTwoFactorCode] = useState('');
  const [error, setError] = useState(null);
  const [isLoggingIn, setIsLoggingIn] = useState(false);

  // Also runs after a successful login, because saving the session renders this page again.
  if (session) {
    return <Navigate to={state?.from ?? '/admin/orders'} replace />;
  }

  const handleSubmit = async (event) => {
    event.preventDefault();
    setIsLoggingIn(true);
    setError(null);
    try {
      const credentials = { email, password };

      if (twoFactorCode.trim() !== '') {
        credentials.two_factor_code = twoFactorCode.trim();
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
        <h1 className="text-xl font-bold">TopUpKH Admin</h1>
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
          <div className="space-y-1">
            <Field
              id="two_factor_code"
              label={kmAdmin.login.twoFactorLabel}
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              value={twoFactorCode}
              onChange={setTwoFactorCode}
            />
            <p className="text-sm text-slate-600">{kmAdmin.login.twoFactorHint}</p>
          </div>
          {error && <Alert>{getErrorMessage(error)}</Alert>}
          <Button type="submit" isLoading={isLoggingIn}>
            {isLoggingIn ? kmAdmin.login.submitting : kmAdmin.login.submit}
          </Button>
        </form>
      </Card>
    </main>
  );
}
