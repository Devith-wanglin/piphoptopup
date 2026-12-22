import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AxiosError } from 'axios';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import client from '../../api/client';
import CheckoutPage from './CheckoutPage';

const ORDER_NUMBER = 'TKH-20250101-0001';
const ORDER_URL = `GET /orders/${ORDER_NUMBER}`;

const GAMES = { games: [{ slug: 'mlbb', name: 'Mobile Legends: Bang Bang', region_notice: 'Global / Cambodia' }] };
const PLAYER = { valid: true, ign: 'Player6789', user_id: '123456789', zone_id: '1234', region: 'KH' };
const PACKAGES = {
  packages: [
    { id: 3, name: '56 Diamonds', sell_price_usd: '0.99', sell_price_khr: 4000, badge_note: null, delivery_time: '1-5 seconds' },
    { id: 9, name: 'Twilight Pass', sell_price_usd: '9.99', sell_price_khr: 40000, badge_note: '1x per account', delivery_time: '1-5 seconds' },
  ],
};
const ORDER = {
  order_number: ORDER_NUMBER,
  status: 'pending_payment',
  game: 'mlbb',
  package_name: '56 Diamonds',
  player_id: '123456789',
  zone_id: '1234',
  player_name: 'Player6789',
  amount_usd: '0.99',
  amount_khr: 4000,
  payment: { method: 'bakong', qr_string: 'MOCK-KHQR', qr_image_url: null, expires_at: '2025-01-01T12:30:00Z' },
  created_at: '2025-01-01T12:00:00Z',
};

const ok = (data, status = 200) => ({ status, data, headers: {} });
const fail = (status, code, headers = {}) => ({ status, data: { error: { code, message: code } }, headers });
const OFFLINE = null;

const PENDING = ok({ data: ORDER });
const PAID = ok({ data: { ...ORDER, status: 'paid', payment: undefined } });
const COMPLETED = ok({ data: { order_number: ORDER_NUMBER, status: 'completed', supplier_ref: 'REF-1' } });
const MANUAL_REVIEW = ok({ data: { order_number: ORDER_NUMBER, status: 'manual_review' } });
const EXPIRED = ok({ data: { order_number: ORDER_NUMBER, status: 'failed', failure_reason: 'payment_expired' } });

/** Answers per request. Each request takes the next answer, and the last answer repeats. */
let answers;
let requests;
let user;

const requestsTo = (url) => requests.filter((request) => request.url === url);
const wait = (seconds) => act(() => vi.advanceTimersByTimeAsync(seconds * 1000));
const click = (role, name) => user.click(screen.getByRole(role, { name }));

/** Opens the page like a customer whose browser reloaded it during the payment. */
const openSavedOrder = async () => {
  localStorage.setItem(
    'topupkh.active_order',
    JSON.stringify({ ...ORDER, gameName: 'Mobile Legends: Bang Bang', localExpiresAt: Date.now() + 30 * 60 * 1000 }),
  );
  render(<CheckoutPage />);
  await wait(0);
};

const findPlayer = async () => {
  render(<CheckoutPage />);
  await wait(0);
  await user.click(screen.getByLabelText('User ID'));
  await user.paste('123456789 (1234)');
  await click('button', 'Check player');
};

const choosePackage = async () => {
  await findPlayer();
  await click('button', 'Yes, choose a package');
  await wait(0);
  await click('radio', /56 Diamonds/);
};

beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  vi.setSystemTime('2025-01-01T12:00:00Z');
  vi.stubGlobal('scrollTo', vi.fn());
  localStorage.clear();
  user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
  requests = [];
  answers = {
    'GET /games': [ok(GAMES)],
    'POST /mlbb/lookup': [ok(PLAYER)],
    'GET /packages': [ok(PACKAGES)],
    'POST /orders': [ok(ORDER, 201)],
    [ORDER_URL]: [PENDING],
  };
  client.defaults.adapter = async (config) => {
    const url = `${config.method.toUpperCase()} ${config.url}`;
    const queue = answers[url];
    const answer = queue.length > 1 ? queue.shift() : queue[0];

    requests.push({ url, params: config.params, body: config.data && JSON.parse(config.data) });
    if (answer === OFFLINE) {
      throw new AxiosError('Network Error', 'ERR_NETWORK', config);
    }
    if (answer.status >= 400) {
      throw new AxiosError('Request failed', 'ERR_BAD_REQUEST', config, null, { ...answer, config });
    }

    return { ...answer, config };
  };
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('player and package', () => {
  it('takes a customer from a pasted ID to a completed top-up', async () => {
    answers[ORDER_URL] = [PENDING, PAID, COMPLETED];
    await findPlayer();

    expect(screen.getByLabelText('Zone ID').value).toBe('1234');
    expect(requestsTo('POST /mlbb/lookup')[0].body).toEqual({ user_id: '123456789', zone_id: '1234' });
    screen.getByText('Player6789');

    await click('button', 'Yes, choose a package');
    await wait(0);
    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'mlbb' });
    screen.getByText('$9.99 / 40,000៛');
    screen.getByText('1x per account');

    await click('radio', /56 Diamonds/);
    await click('button', 'Pay $0.99 / 4,000៛');
    await wait(0);
    expect(requestsTo('POST /orders')[0].body).toEqual({
      game: 'mlbb',
      package_id: 3,
      player_id: '123456789',
      zone_id: '1234',
    });
    screen.getByTitle('Payment QR');
    expect(screen.getByRole('timer').textContent).toMatch(/^(30:00|29:5\d)$/);
    expect(screen.getAllByText(ORDER_NUMBER).length).toBeGreaterThan(0);

    await wait(3);
    screen.getByText('Payment received. Delivering...');
    expect(screen.queryByTitle('Payment QR')).toBeNull();

    await wait(3);
    screen.getByText('Top-up complete');
    screen.getByText('We sent 56 Diamonds to Player6789.');
    screen.getByText('REF-1');

    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(3);
  });

  it.each([
    ['an unknown player', fail(422, 'INVALID_PLAYER'), /could not find this player/],
    ['a lookup outage', fail(503, 'LOOKUP_UNAVAILABLE'), /cannot check players right now/],
    ['a lost connection', OFFLINE, /cannot reach the server/],
    ['an answer without an error code', { status: 502, data: '<html>', headers: {} }, /went wrong on our side/],
  ])('explains %s', async (_, answer, message) => {
    answers['POST /mlbb/lookup'] = [answer];
    await findPlayer();

    expect(screen.getByRole('alert').textContent).toMatch(message);
    expect(screen.queryByRole('button', { name: 'Yes, choose a package' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Check player' }).disabled).toBe(false);
  });

  it('does not send IDs that cannot be valid', async () => {
    render(<CheckoutPage />);
    await wait(0);
    await user.type(screen.getByLabelText('User ID'), '12345');
    await click('button', 'Check player');

    screen.getByText('Enter 6 to 15 digits.');
    screen.getByText('Enter 2 to 5 digits.');
    expect(requestsTo('POST /mlbb/lookup')).toHaveLength(0);
  });

  it('forgets the found player when the ID changes', async () => {
    await findPlayer();
    await user.type(screen.getByLabelText('User ID'), '0');

    expect(screen.queryByText('Player6789')).toBeNull();
    screen.getByRole('button', { name: 'Check player' });
  });

  it('creates one order for a double click', async () => {
    await choosePackage();
    await user.dblClick(screen.getByRole('button', { name: /^Pay/ }));
    await wait(0);

    expect(requestsTo('POST /orders')).toHaveLength(1);
  });

  it('lets the customer try again when no QR can be created', async () => {
    answers['POST /orders'] = [fail(503, 'PAYMENT_UNAVAILABLE'), ok(ORDER, 201)];
    await choosePackage();
    await click('button', /^Pay/);
    expect(screen.getByRole('alert').textContent).toMatch(/Payment is not available right now/);

    await click('button', /^Pay/);
    await wait(0);
    screen.getByTitle('Payment QR');
  });

  it('loads the packages again when the chosen one is gone', async () => {
    answers['POST /orders'] = [fail(404, 'PACKAGE_NOT_FOUND')];
    answers['GET /packages'] = [ok(PACKAGES), ok({ packages: [PACKAGES.packages[1]] })];
    await choosePackage();
    await click('button', /^Pay/);
    await wait(0);

    expect(screen.getByRole('alert').textContent).toMatch(/no longer available/);
    expect(screen.queryByRole('radio', { name: /56 Diamonds/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /^Pay/ })).toBeNull();
  });
});

describe('payment', () => {
  it('finds the order again after a reload and never shows the QR of a paid order', async () => {
    let answerPoll;
    const adapter = client.defaults.adapter;
    client.defaults.adapter = async (config) => {
      await new Promise((resolve) => {
        answerPoll = resolve;
      });

      return adapter(config);
    };
    answers[ORDER_URL] = [PAID];
    await openSavedOrder();

    screen.getByText('Checking your order...');
    expect(screen.queryByTitle('Payment QR')).toBeNull();

    await act(async () => answerPoll());
    screen.getByText('Payment received. Delivering...');
    expect(screen.queryByTitle('Payment QR')).toBeNull();
  });

  it('warns against paying twice before it offers a new order', async () => {
    answers[ORDER_URL] = [EXPIRED];
    await openSavedOrder();

    screen.getByText('This payment QR has expired');
    screen.getByText('If you already paid, please wait or contact support. Do not pay twice.');
    expect(screen.queryByTitle('Payment QR')).toBeNull();
    const button = screen.getByRole('button', { name: 'Create new order' });
    expect(button.disabled).toBe(true);

    await click('checkbox', 'I have not paid for this order.');
    await user.click(button);
    await wait(0);
    expect(screen.getByLabelText('User ID').value).toBe('123456789');
    expect(localStorage).toHaveLength(0);
    expect(requestsTo('POST /orders')).toHaveLength(0);
  });

  it('notices a late payment of an expired order', async () => {
    answers[ORDER_URL] = [EXPIRED, MANUAL_REVIEW];
    await openSavedOrder();
    await wait(3);

    expect(screen.getByText(/We received your payment and are reviewing it manually/).textContent).toBe(
      'We received your payment and are reviewing it manually. Please wait. Do NOT create a new order or pay again.',
    );
    expect(screen.queryByRole('button', { name: 'Create new order' })).toBeNull();

    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(2);
    await click('button', 'Check again');
    expect(requestsTo(ORDER_URL)).toHaveLength(3);
  });

  it('hides the QR when the time is over, even before the server answers', async () => {
    answers[ORDER_URL] = [PENDING, OFFLINE];
    await openSavedOrder();
    await wait(30 * 60);

    expect(screen.queryByTitle('Payment QR')).toBeNull();
    screen.getByText('The payment time is over. Checking your order...');
  });

  it('stops polling 5 minutes after the QR expired', async () => {
    await openSavedOrder();
    await wait(30 * 60);
    answers[ORDER_URL] = [EXPIRED];
    await wait(4 * 60);
    screen.getByText(/still checking for a late payment/);

    await wait(2 * 60);
    expect(screen.queryByText(/still checking for a late payment/)).toBeNull();
    const count = requestsTo(ORDER_URL).length;
    await wait(10 * 60);
    expect(requestsTo(ORDER_URL)).toHaveLength(count);
  });

  it('stops polling 5 minutes after the payment and still says not to pay again', async () => {
    answers[ORDER_URL] = [PAID];
    await openSavedOrder();
    await wait(5 * 60 + 5);

    screen.getByText('Delivery takes longer than usual');
    screen.getByText(/Do NOT create a new order or pay again/);
    const count = requestsTo(ORDER_URL).length;
    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(count);
  });

  it('keeps polling when the connection is lost', async () => {
    answers[ORDER_URL] = [PENDING, OFFLINE, PAID];
    await openSavedOrder();
    await wait(3);
    expect(screen.getByRole('alert').textContent).toMatch(/We keep trying.*do not pay again/);

    await wait(3);
    screen.getByText('Payment received. Delivering...');
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('waits as long as the server asks when there are too many requests', async () => {
    answers[ORDER_URL] = [fail(429, 'RATE_LIMITED', { 'retry-after': '20' }), PENDING];
    await openSavedOrder();
    await wait(19);
    expect(requestsTo(ORDER_URL)).toHaveLength(1);

    await wait(2);
    expect(requestsTo(ORDER_URL)).toHaveLength(2);
  });

  it('explains an unknown order and stops polling', async () => {
    answers[ORDER_URL] = [fail(404, 'ORDER_NOT_FOUND')];
    await openSavedOrder();
    await wait(30);

    screen.getByText('We could not find this order');
    screen.getByText('If you already paid, please wait or contact support. Do not pay twice.');
    expect(requestsTo(ORDER_URL)).toHaveLength(1);
  });

  it('shows the QR image of the gateway and falls back to the QR text', async () => {
    answers[ORDER_URL] = [ok({ data: { ...ORDER, payment: { ...ORDER.payment, qr_image_url: 'https://qr.test/1.png' } } })];
    await openSavedOrder();
    const image = screen.getByRole('img', { name: 'Payment QR' });
    expect(image.getAttribute('src')).toBe('https://qr.test/1.png');

    act(() => image.dispatchEvent(new Event('error')));
    screen.getByTitle('Payment QR');
  });
});
