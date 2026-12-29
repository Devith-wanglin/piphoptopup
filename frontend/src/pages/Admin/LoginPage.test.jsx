import { screen, waitFor } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { orderList } from '../../testing/adminData';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const LOGIN = ok({ data: { user: { id: 1, name: 'Admin', email: 'admin@topupkh.com', role: 'admin' }, token: 'new-token' } });
const PACKAGES = ok({ data: [], game: { id: 1, slug: 'mlbb', name: 'Mobile Legends: Bang Bang' } });

const logIn = async (user) => {
  await user.type(await screen.findByLabelText(kmAdmin.login.email), 'admin@topupkh.com');
  await user.type(screen.getByLabelText(kmAdmin.login.password), 'password');
  await user.click(screen.getByRole('button', { name: kmAdmin.login.submit }));
};

describe('login', () => {
  it('leads to the page the admin wanted and sends the token from then on', async () => {
    const { user, requestsTo } = openAdmin(
      '/admin/packages',
      { 'POST /login': [LOGIN], 'GET /packages': [PACKAGES] },
      { isLoggedIn: false },
    );
    await logIn(user);

    await screen.findByRole('heading', { name: kmAdmin.nav.packages });
    screen.getByText('admin@topupkh.com');
    await screen.findByText(kmAdmin.packages.none);
    expect(requestsTo('POST /login')[0]).toMatchObject({
      body: { email: 'admin@topupkh.com', password: 'password' },
      token: undefined,
    });
    expect(requestsTo('GET /packages')[0].token).toBe('Bearer new-token');
    expect(localStorage.getItem('topupkh.admin_session')).toContain('new-token');
  });

  it.each([
    ['a wrong password', fail(401, 'UNAUTHENTICATED'), km.errors.UNAUTHENTICATED],
    ['too many attempts', fail(429, 'RATE_LIMITED'), km.errors.RATE_LIMITED],
    ['a lost connection', OFFLINE, km.errors.NETWORK_ERROR],
  ])('explains %s', async (_, answer, message) => {
    const { user } = openAdmin('/admin/login', { 'POST /login': [answer] }, { isLoggedIn: false });
    await logIn(user);

    expect((await screen.findByRole('alert')).textContent).toBe(message);
    expect(screen.getByRole('button', { name: kmAdmin.login.submit }).disabled).toBe(false);
    expect(localStorage).toHaveLength(0);
  });

  it('asks for the 2FA code when the server does not say if it is needed, and sends it', async () => {
    const { user, requestsTo } = openAdmin(
      '/admin/packages',
      { 'GET /login': [OFFLINE], 'POST /login': [LOGIN], 'GET /packages': [PACKAGES] },
      { isLoggedIn: false },
    );
    await user.type(await screen.findByLabelText(kmAdmin.login.email), 'owner@topupkh.com');
    await user.type(screen.getByLabelText(kmAdmin.login.password), 'password');
    await user.type(screen.getByLabelText(kmAdmin.login.twoFactorLabel), '123456');
    await user.click(screen.getByRole('button', { name: kmAdmin.login.submit }));

    await screen.findByRole('heading', { name: kmAdmin.nav.packages });
    expect(requestsTo('POST /login')[0]).toMatchObject({
      body: { email: 'owner@topupkh.com', password: 'password', two_factor_code: '123456' },
    });
  });

  it.each([
    ['remembers the device by default', false, true],
    ['does not remember the device when the admin switches it off', true, false],
  ])('%s', async (_, isSwitchedOff, expected) => {
    const { user, requestsTo } = openAdmin(
      '/admin/packages',
      { 'GET /login': [ok({ data: { two_factor: 'code' } })], 'POST /login': [LOGIN], 'GET /packages': [PACKAGES] },
      { isLoggedIn: false },
    );
    const checkbox = await screen.findByLabelText(kmAdmin.login.rememberDevice);
    expect(checkbox.checked).toBe(true);
    if (isSwitchedOff) {
      await user.click(checkbox);
    }
    await user.type(screen.getByLabelText(kmAdmin.login.twoFactorLabel), '123456');
    await logIn(user);

    await screen.findByRole('heading', { name: kmAdmin.nav.packages });
    expect(requestsTo('POST /login')[0].body.remember_device).toBe(expected);
  });

  it('needs no code on a trusted device, and asks for it again after a failed login', async () => {
    const { user, requestsTo } = openAdmin(
      '/admin/login',
      { 'GET /login': [ok({ data: { two_factor: 'trusted_device' } })], 'POST /login': [fail(401, 'UNAUTHENTICATED')] },
      { isLoggedIn: false },
    );
    await screen.findByLabelText(kmAdmin.login.trustedLabel);
    screen.getByText(kmAdmin.login.trustedHint);
    expect(screen.queryByLabelText(kmAdmin.login.rememberDevice)).toBeNull();
    await logIn(user);

    await screen.findByLabelText(kmAdmin.login.twoFactorLabel);
    screen.getByLabelText(kmAdmin.login.rememberDevice);
    expect(requestsTo('POST /login')[0].body).toEqual({ email: 'admin@topupkh.com', password: 'password' });
  });

  it('shows the field for the code only after the server has answered', async () => {
    let answer;
    const slowAnswer = new Promise((resolve) => {
      answer = resolve;
    });
    openAdmin('/admin/login', { 'GET /login': [slowAnswer] }, { isLoggedIn: false });

    await screen.findByLabelText(kmAdmin.login.password);
    expect(screen.queryByLabelText(kmAdmin.login.twoFactorLabel)).toBeNull();
    expect(screen.queryByLabelText(kmAdmin.login.rememberDevice)).toBeNull();

    answer(ok({ data: { two_factor: 'code' } }));
    await screen.findByLabelText(kmAdmin.login.twoFactorLabel);
    screen.getByLabelText(kmAdmin.login.rememberDevice);
  });

  it('shows the field for the code when a login fails before the server has answered', async () => {
    const { user } = openAdmin(
      '/admin/login',
      { 'GET /login': [new Promise(() => {})], 'POST /login': [fail(401, 'UNAUTHENTICATED')] },
      { isLoggedIn: false },
    );
    await logIn(user);

    await screen.findByLabelText(kmAdmin.login.twoFactorLabel);
  });

  it('has no field for the code in mock mode, also after a failed login', async () => {
    const { user } = openAdmin(
      '/admin/login',
      { 'GET /login': [ok({ data: { two_factor: 'off' } })], 'POST /login': [fail(401, 'UNAUTHENTICATED')] },
      { isLoggedIn: false },
    );
    await logIn(user);

    await screen.findByRole('alert');
    expect(screen.queryByLabelText(kmAdmin.login.twoFactorLabel)).toBeNull();
    expect(screen.queryByLabelText(kmAdmin.login.rememberDevice)).toBeNull();
  });

  it('asks for a new login when the token has expired', async () => {
    const { requestsTo } = openAdmin('/admin/orders', { 'GET /orders': [fail(401, 'UNAUTHENTICATED')] });

    await screen.findByLabelText(kmAdmin.login.password);
    expect(requestsTo('GET /orders')[0].token).toBe('Bearer test-token');
    expect(localStorage).toHaveLength(0);
  });

  it.each(['/admin', '/admin/unknown'])('opens the orders for %s', async (path) => {
    openAdmin(path, { 'GET /orders': [orderList([])] });

    await screen.findByRole('heading', { name: kmAdmin.nav.orders });
  });

  it.each([
    ['the server answers', ok({ ok: true })],
    ['the server cannot be reached', OFFLINE],
  ])('logs out when %s', async (_, answer) => {
    const { user, requestsTo } = openAdmin('/admin/orders', {
      'GET /orders': [orderList([])],
      'POST /logout': [answer],
    });
    await user.click(await screen.findByRole('button', { name: kmAdmin.nav.logOut }));

    await screen.findByLabelText(kmAdmin.login.password);
    expect(requestsTo('POST /logout')[0].token).toBe('Bearer test-token');
    await waitFor(() => expect(localStorage).toHaveLength(0));
  });
});
