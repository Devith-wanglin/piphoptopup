import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import client from '../../api/client';
import App from '../../App';
import km from '../../locales/km';
import { createFakeApi, fail, OFFLINE, ok } from '../../testing/fakeApi';
// App loads this file on demand. Loading it here keeps the first test from waiting for it.
import './MyOrdersPage';

const CUSTOMER = ok({ data: { id: 7, name: 'Sok', email: 'sok@example.com' } });
const GUEST = fail(401, 'UNAUTHENTICATED');
const ORDER = {
  order_number: 'TKH-20250101-0001',
  status: 'completed',
  game: 'mlbb',
  package_name: '56 Diamonds',
  player_id: '123456789',
  zone_id: '1234',
  player_name: 'Player6789',
  amount_usd: '0.99',
  amount_khr: 4000,
  created_at: '2025-01-01T18:30:00Z',
  completed_at: '2025-01-01T18:31:00Z',
};
const list = (orders, { page = 1, lastPage = 1 } = {}) =>
  ok({ data: orders, meta: { current_page: page, per_page: 20, total: orders.length, last_page: lastPage } });

let answers;
let requests;
let user;

const requestsTo = (url) => requests.filter((request) => request.url === url);
const click = (name) => user.click(screen.getByRole('button', { name }));
const submit = (name) => user.click(screen.getAllByRole('button', { name }).find(({ type }) => type === 'submit'));

const openPage = () =>
  render(
    <MemoryRouter initialEntries={['/my-orders']}>
      <App />
    </MemoryRouter>,
  );

const fillLogin = async () => {
  await user.type(await screen.findByLabelText(km.account.email), 'sok@example.com');
  await user.type(screen.getByLabelText(km.account.password), 'secret-123');
};

beforeEach(() => {
  vi.stubGlobal('scrollTo', vi.fn());
  user = userEvent.setup();
  answers = {
    'GET /auth/me': [GUEST, CUSTOMER],
    'POST /auth/login': [CUSTOMER],
    'POST /auth/register': [{ ...CUSTOMER, status: 201 }],
    'POST /auth/logout': [ok({ ok: true })],
    'GET /my/orders': [list([ORDER])],
  };
  ({ adapter: client.defaults.adapter, requests } = createFakeApi(answers));
});

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('account', () => {
  it('logs in and shows the orders without loading the page again', async () => {
    openPage();
    await fillLogin();
    expect(screen.getByLabelText(km.account.password).autocomplete).toBe('current-password');
    await submit(km.account.login);

    await screen.findByText(ORDER.order_number);
    screen.getByText('Sok');
    expect(requestsTo('POST /auth/login')[0].body).toEqual({ email: 'sok@example.com', password: 'secret-123' });
    expect(requests.map(({ url }) => url)).toEqual([
      'GET /auth/me',
      'GET /sanctum/csrf-cookie',
      'POST /auth/login',
      'GET /auth/me',
      'GET /my/orders',
    ]);
  });

  it.each([
    ['a wrong password', fail(401, 'UNAUTHENTICATED'), km.errors.UNAUTHENTICATED],
    ['too many tries', fail(429, 'RATE_LIMITED'), km.errors.RATE_LIMITED],
    ['an expired page', fail(419, 'CSRF_TOKEN_MISMATCH'), km.errors.CSRF_TOKEN_MISMATCH],
  ])('explains %s and keeps what was typed', async (_, answer, message) => {
    answers['POST /auth/login'] = [answer];
    openPage();
    await fillLogin();
    await submit(km.account.login);

    expect((await screen.findByRole('alert')).textContent).toBe(message);
    expect(screen.getByLabelText(km.account.email).value).toBe('sok@example.com');
    expect(requestsTo('GET /my/orders')).toHaveLength(0);
  });

  it('registers a new customer', async () => {
    openPage();
    await fillLogin();
    await click(km.account.register);
    await user.type(screen.getByLabelText(km.account.name), 'Sok');
    expect(screen.getByLabelText(km.account.password).autocomplete).toBe('new-password');
    await user.type(screen.getByLabelText(km.account.passwordAgain), 'secret-123');
    await submit(km.account.register);

    await screen.findByText(ORDER.order_number);
    expect(requestsTo('POST /auth/register')[0].body).toEqual({
      name: 'Sok',
      email: 'sok@example.com',
      password: 'secret-123',
      password_confirmation: 'secret-123',
    });
  });

  it('checks the fields first, and moves to the first wrong one', async () => {
    openPage();
    await screen.findByLabelText(km.account.email);
    await click(km.account.register);
    await user.type(screen.getByLabelText(km.account.name), 'Sok');
    await user.type(screen.getByLabelText(km.account.email), 'sok');
    // 25 Khmer letters are 75 bytes, and the server takes 72.
    await user.type(screen.getByLabelText(km.account.password), 'ក'.repeat(25));
    await submit(km.account.register);

    const email = screen.getByRole('textbox', { name: km.account.email, description: km.account.emailRule });
    expect(document.activeElement).toBe(email);
    expect(email.getAttribute('aria-invalid')).toBe('true');
    screen.getByText(km.account.passwordRule);
    screen.getByText(km.account.passwordMismatch);
    expect(requestsTo('POST /auth/register')).toHaveLength(0);
  });

  it('says in Khmer that an email address is taken', async () => {
    answers['POST /auth/register'] = [
      fail(400, 'VALIDATION_FAILED', { details: { email: ['The email has already been taken.'] } }),
    ];
    openPage();
    await fillLogin();
    await click(km.account.register);
    await user.type(screen.getByLabelText(km.account.name), 'Sok');
    await user.type(screen.getByLabelText(km.account.passwordAgain), 'secret-123');
    await submit(km.account.register);

    const email = await screen.findByRole('textbox', { name: km.account.email, description: km.account.emailTaken });
    expect(document.activeElement).toBe(email);
    expect(screen.queryByText(/already been taken/)).toBeNull();
  });

  it('leads back to the form after a logout', async () => {
    answers['GET /auth/me'] = [CUSTOMER, GUEST];
    openPage();
    await screen.findByText(ORDER.order_number);
    await click(km.account.logOut);

    await screen.findByLabelText(km.account.email);
    expect(requestsTo('POST /auth/logout')).toHaveLength(1);
    expect(screen.queryByText(ORDER.order_number)).toBeNull();
  });

  it('says when the logout did not work, because others may use the device', async () => {
    answers['GET /auth/me'] = [CUSTOMER];
    answers['POST /auth/logout'] = [OFFLINE];
    openPage();
    await screen.findByText(ORDER.order_number);
    await click(km.account.logOut);

    expect((await screen.findByRole('alert')).textContent).toBe(km.errors.NETWORK_ERROR);
    screen.getByText(ORDER.order_number);
  });

  it('leads back to the form when the session has expired', async () => {
    answers['GET /auth/me'] = [CUSTOMER, GUEST];
    answers['GET /my/orders'] = [GUEST];
    openPage();

    await screen.findByLabelText(km.account.email);
    expect(screen.queryByText(km.errors.UNAUTHENTICATED)).toBeNull();
  });
});

describe('order history', () => {
  beforeEach(() => {
    answers['GET /auth/me'] = [CUSTOMER];
  });

  it('shows what was bought, for whom, and when in Cambodia', async () => {
    openPage();
    const card = within((await screen.findByText(ORDER.order_number)).closest('li'));

    ['Mobile Legends', 'ពេជ្រ 56 គ្រាប់', '123456789 (1234)', '$0.99 / 4,000៛', '2025-01-02 01:30'].forEach((text) =>
      card.getByText(text),
    );
    card.getByText(km.myOrders.status.completed);
    expect(screen.queryByRole('navigation', { name: km.common.pages })).toBeNull();
    expect(screen.getByRole('link', { name: km.myOrders.backToShop }).getAttribute('href')).toBe('/');
  });

  it('has more pages', async () => {
    answers['GET /my/orders'] = [
      list([ORDER], { lastPage: 2 }),
      list([{ ...ORDER, order_number: 'TKH-20250101-0021', status: 'failed' }], { page: 2, lastPage: 2 }),
    ];
    openPage();
    await screen.findByText(ORDER.order_number);
    await click(km.common.nextPage);

    await screen.findByText('TKH-20250101-0021');
    screen.getByText(km.myOrders.status.failed);
    expect(screen.queryByText(ORDER.order_number)).toBeNull();
    expect(requestsTo('GET /my/orders').map(({ params }) => params)).toEqual([{ page: 1 }, { page: 2 }]);
  });

  it('says when there is none', async () => {
    answers['GET /my/orders'] = [list([])];
    openPage();

    await screen.findByText(km.myOrders.none);
  });

  it('can be loaded again after an error', async () => {
    answers['GET /my/orders'] = [fail(500, 'SERVER_ERROR'), list([ORDER])];
    openPage();
    await screen.findByText(km.errors.SERVER_ERROR);
    await click(km.common.tryAgain);

    await screen.findByText(ORDER.order_number);
  });
});
