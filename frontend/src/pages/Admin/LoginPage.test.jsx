import { screen, waitFor } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { orderList } from '../../testing/adminData';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const LOGIN = ok({ data: { user: { id: 1, name: 'Admin', email: 'admin@topupkh.com', role: 'admin' }, token: 'new-token' } });
const PACKAGES = ok({ data: [], game: { id: 1, slug: 'mlbb', name: 'Mobile Legends: Bang Bang' } });

const logIn = async (user) => {
  await user.type(await screen.findByLabelText('Email'), 'admin@topupkh.com');
  await user.type(screen.getByLabelText('Password'), 'password');
  await user.click(screen.getByRole('button', { name: 'Log in' }));
};

describe('login', () => {
  it('leads to the page the admin wanted and sends the token from then on', async () => {
    const { user, requestsTo } = openAdmin(
      '/admin/packages',
      { 'POST /login': [LOGIN], 'GET /packages': [PACKAGES] },
      { isLoggedIn: false },
    );
    await logIn(user);

    await screen.findByRole('heading', { name: 'Packages' });
    screen.getByText('admin@topupkh.com');
    await screen.findByText('There are no packages yet.');
    expect(requestsTo('POST /login')[0]).toMatchObject({
      body: { email: 'admin@topupkh.com', password: 'password' },
      token: undefined,
    });
    expect(requestsTo('GET /packages')[0].token).toBe('Bearer new-token');
    expect(localStorage.getItem('topupkh.admin_session')).toContain('new-token');
  });

  it.each([
    ['a wrong password', fail(401, 'UNAUTHENTICATED'), 'Wrong email or password.'],
    ['too many attempts', fail(429, 'RATE_LIMITED'), 'Too many requests. Please wait a minute and try again.'],
    ['a lost connection', OFFLINE, 'We cannot reach the server. Please check your internet connection.'],
  ])('explains %s', async (_, answer, message) => {
    const { user } = openAdmin('/admin/login', { 'POST /login': [answer] }, { isLoggedIn: false });
    await logIn(user);

    expect((await screen.findByRole('alert')).textContent).toBe(message);
    expect(screen.getByRole('button', { name: 'Log in' }).disabled).toBe(false);
    expect(localStorage).toHaveLength(0);
  });

  it('asks for a new login when the token has expired', async () => {
    const { requestsTo } = openAdmin('/admin/orders', { 'GET /orders': [fail(401, 'UNAUTHENTICATED')] });

    await screen.findByLabelText('Password');
    expect(requestsTo('GET /orders')[0].token).toBe('Bearer test-token');
    expect(localStorage).toHaveLength(0);
  });

  it.each(['/admin', '/admin/unknown'])('opens the orders for %s', async (path) => {
    openAdmin(path, { 'GET /orders': [orderList([])] });

    await screen.findByRole('heading', { name: 'Orders' });
  });

  it.each([
    ['the server answers', ok({ ok: true })],
    ['the server cannot be reached', OFFLINE],
  ])('logs out when %s', async (_, answer) => {
    const { user, requestsTo } = openAdmin('/admin/orders', {
      'GET /orders': [orderList([])],
      'POST /logout': [answer],
    });
    await user.click(await screen.findByRole('button', { name: 'Log out' }));

    await screen.findByLabelText('Password');
    expect(requestsTo('POST /logout')[0].token).toBe('Bearer test-token');
    await waitFor(() => expect(localStorage).toHaveLength(0));
  });
});
