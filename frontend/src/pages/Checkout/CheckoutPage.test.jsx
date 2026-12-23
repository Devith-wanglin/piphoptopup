import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import client from '../../api/client';
import { createFakeApi, fail, OFFLINE, ok } from '../../testing/fakeApi';
import CheckoutPage from './CheckoutPage';

const ORDER_NUMBER = 'TKH-20250101-0001';
const PUBLIC_TOKEN = '3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11';
const ORDER_URL = `GET /orders/t/${PUBLIC_TOKEN}`;

const MLBB = {
  slug: 'mlbb',
  name: 'Mobile Legends: Bang Bang',
  input_type: 'uid_zone',
  region_notice: 'Global / Cambodia',
};
const FREE_FIRE = {
  slug: 'freefire',
  name: 'Garena Free Fire',
  input_type: 'uid',
  region_notice: 'Supports KH / SG / MY / PH accounts',
};
const ROBLOX = { slug: 'roblox', name: 'Roblox', input_type: 'username', region_notice: 'Gift card code in USD' };
const GAMES = { games: [MLBB, FREE_FIRE, ROBLOX] };
const PLAYER = { valid: true, ign: 'Player6789', user_id: '123456789', zone_id: '1234', region: 'KH' };
const PACKAGES = {
  packages: [
    { id: 3, name: '56 Diamonds', sell_price_usd: '0.99', sell_price_khr: 4000, badge_note: null, delivery_time: '1-5 seconds' },
    { id: 9, name: 'Twilight Pass', sell_price_usd: '9.99', sell_price_khr: 40000, badge_note: '1x per account', delivery_time: '1-5 seconds' },
  ],
};
const ORDER = {
  public_token: PUBLIC_TOKEN,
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

const FREE_FIRE_PLAYER = { valid: true, nickname: 'FFPlayer7890', uid: '1234567890', server: 'freefire', region: 'KH' };
const FREE_FIRE_ORDER = {
  ...ORDER,
  game: 'freefire',
  player_id: '1234567890',
  zone_id: null,
  player_name: 'FFPlayer7890',
};

<<<<<<< HEAD
// The token is only in the answer to POST /orders.
const PENDING = ok({ data: { ...ORDER, public_token: undefined } });
const PAID = ok({ data: { ...ORDER, public_token: undefined, status: 'paid', payment: undefined } });
=======
const GIFT_CARD = { id: 25, name: '$10 Gift Card', sell_price_usd: '10.79', sell_price_khr: 43200, badge_note: null, delivery_time: '1-5 seconds' };
const ROBLOX_ORDER = {
  ...ORDER,
  game: 'roblox',
  package_name: '$10 Gift Card',
  player_id: 'Builder_KH',
  zone_id: null,
  player_name: 'Builder_KH',
  pin_token: 'token-1',
};
const PIN_URL = `POST /orders/${ORDER_NUMBER}/pin`;
const PIN = ok({ data: { order_number: ORDER_NUMBER, code: 'ABCD-1234-5678', value_usd: '10.00' } });

const PENDING = ok({ data: ORDER });
const PAID = ok({ data: { ...ORDER, status: 'paid', payment: undefined } });
>>>>>>> origin/main
const COMPLETED = ok({ data: { order_number: ORDER_NUMBER, status: 'completed', supplier_ref: 'REF-1' } });
const MANUAL_REVIEW = ok({ data: { order_number: ORDER_NUMBER, status: 'manual_review' } });
const EXPIRED = ok({ data: { order_number: ORDER_NUMBER, status: 'failed', failure_reason: 'payment_expired' } });

let answers;
let requests;
let user;

const requestsTo = (url) => requests.filter((request) => request.url === url);
const wait = (seconds) => act(() => vi.advanceTimersByTimeAsync(seconds * 1000));
const click = (role, name) => user.click(screen.getByRole(role, { name }));

/** Opens the page like a customer whose browser reloaded it during the payment. */
const openSavedOrder = async (order = ORDER) => {
  const { name } = GAMES.games.find(({ slug }) => slug === order.game);

  localStorage.setItem(
    'topupkh.active_order',
    JSON.stringify({ ...order, gameName: name, localExpiresAt: Date.now() + 30 * 60 * 1000 }),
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

const chooseFreeFire = async () => {
  render(<CheckoutPage />);
  await wait(0);
  await click('radio', 'Garena Free Fire');
};

const fillRobloxForm = async (username) => {
  render(<CheckoutPage />);
  await wait(0);
  await click('radio', 'Roblox');
  await user.type(screen.getByLabelText('Roblox username'), username);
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
  answers = {
    'GET /games': [ok(GAMES)],
    'POST /mlbb/lookup': [ok(PLAYER)],
    'POST /freefire/lookup': [ok(FREE_FIRE_PLAYER)],
    'GET /packages': [ok(PACKAGES)],
    'POST /orders': [ok(ORDER, 201)],
    [ORDER_URL]: [PENDING],
  };
  ({ adapter: client.defaults.adapter, requests } = createFakeApi(answers));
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

describe('games', () => {
  it('sells Free Fire with one ID and without a zone', async () => {
    answers['POST /orders'] = [ok(FREE_FIRE_ORDER, 201)];
    answers[ORDER_URL] = [ok({ data: FREE_FIRE_ORDER })];
    await chooseFreeFire();

    screen.getByText('Supports KH / SG / MY / PH accounts');
    expect(screen.queryByLabelText('Zone ID')).toBeNull();
    await user.type(screen.getByLabelText('Player ID (UID)'), '1234567890');
    await click('button', 'Check player');
    expect(requestsTo('POST /freefire/lookup')[0].body).toEqual({ uid: '1234567890' });
    screen.getByText('FFPlayer7890');
    screen.getByText('Region: KH');

    await click('button', 'Yes, choose a package');
    await wait(0);
    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'freefire' });
    screen.getByText('Garena Free Fire');
    screen.getByText('1234567890');

    await click('radio', /56 Diamonds/);
    await click('button', /^Pay/);
    await wait(0);
    expect(requestsTo('POST /orders')[0].body).toEqual({ game: 'freefire', package_id: 3, player_id: '1234567890' });
    screen.getByTitle('Payment QR');
    screen.getByText('FFPlayer7890 - 1234567890');
    expect(requestsTo('POST /mlbb/lookup')).toHaveLength(0);
  });

  it('starts with the first game and keeps one game selected', async () => {
    render(<CheckoutPage />);
    await wait(0);
    screen.getByText('Global / Cambodia');
    await click('radio', 'Mobile Legends: Bang Bang');

    expect(screen.getByRole('radio', { name: 'Mobile Legends: Bang Bang' }).getAttribute('aria-checked')).toBe('true');
    screen.getByLabelText('Zone ID');
  });

  it('forgets the ID and the player of the other game', async () => {
    await findPlayer();
    await click('radio', 'Garena Free Fire');

    expect(screen.queryByText('Player6789')).toBeNull();
    expect(screen.getByLabelText('Player ID (UID)').value).toBe('');
    await click('button', 'Check player');
    screen.getByText('Enter 6 to 15 digits.');
    expect(screen.queryByText('Enter 2 to 5 digits.')).toBeNull();
    expect(requestsTo('POST /freefire/lookup')).toHaveLength(0);
  });

  it('opens the form of the same game again for a new order', async () => {
    answers[ORDER_URL] = [EXPIRED];
    await openSavedOrder(FREE_FIRE_ORDER);
    await click('checkbox', 'I have not paid for this order.');
    await click('button', 'Create new order');
    await wait(0);

    expect(screen.getByLabelText('Player ID (UID)').value).toBe('1234567890');
    screen.getByText('FFPlayer7890');
  });

  it('does not offer a game that it does not know', async () => {
    answers['GET /games'] = [ok({ games: [FREE_FIRE, { slug: 'pubg', name: 'PUBG', input_type: 'uid' }] })];
    render(<CheckoutPage />);
    await wait(0);

    expect(screen.getAllByRole('radio').map(({ textContent }) => textContent)).toEqual(['Garena Free Fire']);
    screen.getByLabelText('Player ID (UID)');
  });

  it('sells a Roblox gift card and shows the code after the payment', async () => {
    Object.assign(answers, {
      'GET /packages': [ok({ packages: [GIFT_CARD] })],
      'POST /orders': [ok(ROBLOX_ORDER, 201)],
      [ORDER_URL]: [COMPLETED],
      [PIN_URL]: [PIN],
    });
    await fillRobloxForm('Builder_KH');
    await click('checkbox', /I am 16 or older/);
    await click('button', 'Choose a gift card');
    await wait(0);
    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'roblox' });

    await click('radio', /\$10 Gift Card/);
    await click('button', 'Pay $10.79 / 43,200៛');
    await wait(0);
    expect(requestsTo('POST /orders')[0].body).toEqual({
      game: 'roblox',
      package_id: 25,
      player_id: 'Builder_KH',
      age_verified: true,
    });

    screen.getByText('Your gift card is ready');
    expect(screen.getByTestId('pin').textContent).toBe('ABCD-1234-5678');
    expect(requestsTo(PIN_URL)[0].body).toEqual({ pin_token: 'token-1' });
    expect(localStorage.getItem('topupkh.active_order')).not.toContain('ABCD-1234-5678');
  });

  it('does not continue without the age and a possible username', async () => {
    await fillRobloxForm('a_b_c');
    await click('button', 'Choose a gift card');

    screen.getByText(/Enter your Roblox username/);
    screen.getByText(/You must be 16 or older/);

    await user.clear(screen.getByLabelText('Roblox username'));
    await user.type(screen.getByLabelText('Roblox username'), 'Builder_KH');
    await click('button', 'Choose a gift card');
    screen.getByText(/You must be 16 or older/);
    expect(screen.queryByText(/Enter your Roblox username/)).toBeNull();
    expect(requestsTo('GET /packages')).toHaveLength(0);
  });

  it('shows the code again after a reload and keeps it until the customer has saved it', async () => {
    answers[ORDER_URL] = [COMPLETED];
    answers[PIN_URL] = [OFFLINE, PIN];
    await openSavedOrder(ROBLOX_ORDER);
    await wait(0);
    expect(screen.getByRole('alert').textContent).toMatch(/cannot reach the server/);

    await click('button', 'Try again');
    await wait(0);
    expect(screen.getByTestId('pin').textContent).toBe('ABCD-1234-5678');
    expect(screen.getByRole('button', { name: 'Buy again' }).disabled).toBe(true);

    await click('checkbox', /I saved my code/);
    await click('button', 'Buy again');
    await wait(0);
    expect(screen.getByLabelText('Roblox username').value).toBe('Builder_KH');
    expect(screen.getByRole('checkbox', { name: /I am 16 or older/ }).checked).toBe(false);
  });

  it('explains that a gift card is out of stock', async () => {
    answers['GET /packages'] = [ok({ packages: [GIFT_CARD] })];
    answers['POST /orders'] = [fail(422, 'PIN_OUT_OF_STOCK')];
    await fillRobloxForm('Builder_KH');
    await click('checkbox', /I am 16 or older/);
    await click('button', 'Choose a gift card');
    await wait(0);
    await click('radio', /\$10 Gift Card/);
    await click('button', /^Pay/);
    await wait(0);

    expect(screen.getByRole('alert').textContent).toMatch(/out of stock/);
  });

  it('lets the customer try again when the games cannot be loaded', async () => {
    answers['GET /games'] = [OFFLINE, ok(GAMES)];
    render(<CheckoutPage />);
    await wait(0);
    expect(screen.getByRole('alert').textContent).toMatch(/cannot reach the server/);

    await click('button', 'Try again');
    await wait(0);
    screen.getByLabelText('User ID');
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

  it('starts over when the saved order has no token', async () => {
    await openSavedOrder({ ...ORDER, public_token: undefined });

    screen.getByLabelText('User ID');
    expect(requests.map(({ url }) => url)).toEqual(['GET /games']);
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
    answers[ORDER_URL] = [fail(429, 'RATE_LIMITED', { headers: { 'retry-after': '20' } }), PENDING];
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
