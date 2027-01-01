import { act, cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, MemoryRouter, RouterProvider } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import page from '../../../index.html?raw';
import client from '../../api/client';
import en from '../../locales/en';
import km from '../../locales/km';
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
  delivery_types: ['api_direct'],
};
const FREE_FIRE = {
  slug: 'freefire',
  name: 'Garena Free Fire',
  input_type: 'uid',
  region_notice: 'Supports KH / SG / MY / PH accounts',
  delivery_types: ['api_direct'],
};
const ROBLOX = {
  slug: 'roblox',
  name: 'Roblox',
  input_type: 'username',
  region_notice: 'Gift card code in USD',
  delivery_types: ['pin_stock'],
  robux_send: { in_stock: false, group_url: null },
};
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

const GIFT_CARD = { id: 25, name: '1000 Robux Gift Card', sell_price_usd: '10.79', sell_price_khr: 43200, badge_note: null, delivery_time: '1-5 seconds' };
const ROBLOX_ORDER = {
  ...ORDER,
  game: 'roblox',
  package_name: '1000 Robux Gift Card',
  player_id: 'Builder_KH',
  zone_id: null,
  player_name: 'Builder_KH',
};
const ROBUX_ORDER = { ...ROBLOX_ORDER, package_name: '100 Robux', delivery_type: 'api_direct', player_name: 'Builder' };
const AGE = new RegExp(km.roblox.ageConfirm(16));

// The token is only in the answer to POST /orders.
const PENDING = ok({ data: { ...ORDER, public_token: undefined } });
const PAID = ok({ data: { ...ORDER, public_token: undefined, status: 'paid', payment: undefined } });
const COMPLETED = ok({ data: { order_number: ORDER_NUMBER, status: 'completed', supplier_ref: 'REF-1' } });
const GIFT_CARD_READY = ok({
  data: { order_number: ORDER_NUMBER, status: 'completed', supplier_ref: 'REF-1', delivered_pin: 'ABCD-1234-5678' },
});
const MANUAL_REVIEW = ok({ data: { order_number: ORDER_NUMBER, status: 'manual_review' } });
const FAILED = ok({ data: { order_number: ORDER_NUMBER, status: 'failed', failure_reason: 'supplier_failed' } });
const EXPIRED = ok({ data: { order_number: ORDER_NUMBER, status: 'failed', failure_reason: 'payment_expired' } });

let answers;
let requests;
let user;

const requestsTo = (url) => requests.filter((request) => request.url === url);
const wait = (seconds) => act(() => vi.advanceTimersByTimeAsync(seconds * 1000));
const click = (role, name) => user.click(screen.getByRole(role, { name }));

/** The time on the timer in seconds, for example 899 for "14:59". */
const secondsLeft = () => {
  const [minutes, seconds] = screen.getByRole('timer').textContent.split(':').map(Number);

  return minutes * 60 + seconds;
};

/** Opens the page like a customer whose browser reloaded it during the payment. */
const openSavedOrder = async (order = ORDER, minutesLeft = 30) => {
  const { name } = GAMES.games.find(({ slug }) => slug === order.game);

  localStorage.setItem(
    'topupkh.active_order',
    JSON.stringify({ ...order, gameName: name, localExpiresAt: Date.now() + minutesLeft * 60 * 1000 }),
  );
  render(<CheckoutPage />, { wrapper: MemoryRouter });
  await wait(0);
};

const findPlayer = async () => {
  render(<CheckoutPage />, { wrapper: MemoryRouter });
  await wait(0);
  await user.click(screen.getByLabelText(km.fields.userId));
  await user.paste('123456789 (1234)');
  await click('button', km.player.check);
};

const chooseFreeFire = async () => {
  render(<CheckoutPage />, { wrapper: MemoryRouter });
  await wait(0);
  await click('radio', 'Garena Free Fire');
};

/** Robux are the first product of Roblox (Roblox/RobuxForm.test.jsx), and gift cards the second. */
const fillGiftCardForm = async (username) => {
  render(<CheckoutPage />, { wrapper: MemoryRouter });
  await wait(0);
  await click('radio', 'Roblox');
  await click('radio', 'Roblox Gift Card');
  await user.type(screen.getByLabelText(km.roblox.username), username);
};

const choosePackage = async () => {
  await findPlayer();
  await click('button', km.player.confirm);
  await wait(0);
  await click('radio', /ពេជ្រ 56 គ្រាប់/);
};

beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  vi.setSystemTime('2025-01-01T12:00:00Z');
  vi.stubGlobal('scrollTo', vi.fn());
  // jsdom has no layout, and so no ResizeObserver. The checkbox of Radix needs one inside a form.
  vi.stubGlobal('ResizeObserver', class {
    observe() {}
    unobserve() {}
    disconnect() {}
  });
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
  vi.unstubAllEnvs();
  vi.restoreAllMocks();
});

describe('player and package', () => {
  it('takes a customer from a pasted ID to a completed top-up', async () => {
    answers[ORDER_URL] = [PENDING, PAID, COMPLETED];
    await findPlayer();

    expect(screen.getByLabelText(km.fields.zoneId).value).toBe('1234');
    expect(requestsTo('POST /mlbb/lookup')[0].body).toEqual({ user_id: '123456789', zone_id: '1234' });
    screen.getByText('Player6789');

    await click('button', km.player.confirm);
    await wait(0);
    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'mlbb' });
    screen.getByText('$9.99 / 40,000៛');
    screen.getByText('ទិញបានម្ដងគត់ក្នុងមួយគណនី');

    await click('radio', /ពេជ្រ 56 គ្រាប់/);
    screen.getByText('សរុប: $0.99 (4,000៛)');
    await click('button', km.packages.pay);
    await wait(0);
    expect(requestsTo('POST /orders')[0].body).toEqual({
      game: 'mlbb',
      package_id: 3,
      player_id: '123456789',
      payment_method: 'bakong_khqr',
      zone_id: '1234',
    });
    screen.getByTitle(km.payment.qr);
    expect(screen.getByRole('timer').textContent).toMatch(/^(30:00|29:5\d)$/);
    expect(screen.getAllByText(ORDER_NUMBER).length).toBeGreaterThan(0);

    await wait(3);
    screen.getByText(km.order.paid);
    expect(screen.queryByTitle(km.payment.qr)).toBeNull();

    await wait(3);
    screen.getByText(km.order.completed);
    screen.getByText('យើងបានផ្ញើ ពេជ្រ 56 គ្រាប់ ទៅឱ្យ Player6789 ហើយ។');
    screen.getByText('REF-1');

    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(3);
  });

  it.each([
    ['an unknown player', fail(422, 'INVALID_PLAYER'), km.errors.INVALID_PLAYER],
    ['a lookup outage', fail(503, 'LOOKUP_UNAVAILABLE'), km.errors.LOOKUP_UNAVAILABLE],
    ['a lost connection', OFFLINE, km.errors.NETWORK_ERROR],
    ['an error code without a text', fail(503, 'NEW_CODE'), km.errors.SERVER_ERROR],
    ['an answer without an error code', { status: 502, data: '<html>', headers: {} }, km.errors.SERVER_ERROR],
  ])('explains %s', async (_, answer, message) => {
    answers['POST /mlbb/lookup'] = [answer];
    await findPlayer();

    expect(screen.getByRole('alert').textContent).toBe(message);
    expect(screen.queryByRole('button', { name: km.player.confirm })).toBeNull();
    expect(screen.getByRole('button', { name: km.player.check }).disabled).toBe(false);
  });

  it('does not send IDs that cannot be valid', async () => {
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    await user.type(screen.getByLabelText(km.fields.userId), '12345');
    await click('button', km.player.check);

    screen.getByText(km.player.playerIdRule);
    screen.getByText(km.player.zoneIdRule);
    expect(document.activeElement).toBe(screen.getByLabelText(km.fields.userId));

    await user.type(screen.getByLabelText(km.fields.userId), '6');
    await click('button', km.player.check);
    expect(screen.queryByText(km.player.playerIdRule)).toBeNull();
    expect(document.activeElement).toBe(screen.getByLabelText(km.fields.zoneId));
    expect(requestsTo('POST /mlbb/lookup')).toHaveLength(0);
  });

  it('understands digits of a Khmer keyboard', async () => {
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    await user.type(screen.getByLabelText(km.fields.userId), '១២៣៤៥៦៧៨៩');
    await user.type(screen.getByLabelText(km.fields.zoneId), '១២៣៤');
    await click('button', km.player.check);

    expect(requestsTo('POST /mlbb/lookup')[0].body).toEqual({ user_id: '123456789', zone_id: '1234' });
  });

  it('forgets the found player when the ID changes', async () => {
    await findPlayer();
    await user.type(screen.getByLabelText(km.fields.userId), '0');

    expect(screen.queryByText('Player6789')).toBeNull();
    screen.getByRole('button', { name: km.player.check });
  });

  it('shows the price of a package in dollars and in riel', async () => {
    await choosePackage();
    const card = within(screen.getByRole('radio', { name: /Twilight Pass/ }).closest('label'));

    card.getByText('$9.99');
    card.getByText('40,000៛');
  });

  it('creates one order for a double click', async () => {
    await choosePackage();
    await user.dblClick(screen.getByRole('button', { name: km.packages.pay }));
    await wait(0);

    expect(requestsTo('POST /orders')).toHaveLength(1);
  });

  it('lets the customer try again when no QR can be created', async () => {
    answers['POST /orders'] = [fail(503, 'PAYMENT_UNAVAILABLE'), ok(ORDER, 201)];
    await choosePackage();
    await click('button', km.packages.pay);
    expect(screen.getByRole('alert').textContent).toBe(km.errors.PAYMENT_UNAVAILABLE);

    await click('button', km.packages.pay);
    await wait(0);
    screen.getByTitle(km.payment.qr);
  });

  // The server decides whether a package can be sold. The customer reads our Khmer text, never the English message
  // and never the name of the supplier.
  it.each([
    ['out of stock', fail(409, 'OUT_OF_STOCK'), km.errors.OUT_OF_STOCK],
    ['stock cannot be checked', fail(503, 'SUPPLIER_CHECK_UNAVAILABLE'), km.errors.SUPPLIER_CHECK_UNAVAILABLE],
  ])('says in Khmer when it is %s, without naming the supplier', async (_, answer, message) => {
    answers['POST /orders'] = [answer];
    await choosePackage();
    await click('button', km.packages.pay);
    await wait(0);

    const alert = screen.getByRole('alert').textContent;
    expect(alert).toBe(message);
    expect(alert).not.toMatch(/[A-Za-z]/);
    expect(screen.queryByTitle(km.payment.qr)).toBeNull();
  });

  it('loads the packages again when the chosen one is gone', async () => {
    answers['POST /orders'] = [fail(404, 'PACKAGE_NOT_FOUND')];
    answers['GET /packages'] = [ok(PACKAGES), ok({ packages: [PACKAGES.packages[1]] })];
    await choosePackage();
    await click('button', km.packages.pay);
    await wait(0);

    expect(screen.getByRole('alert').textContent).toBe(km.errors.PACKAGE_NOT_FOUND);
    expect(screen.queryByRole('radio', { name: /ពេជ្រ 56 គ្រាប់/ })).toBeNull();
    expect(screen.queryByRole('button', { name: km.packages.pay })).toBeNull();
  });
});

describe('games', () => {
  it('sells Free Fire with one ID and without a zone', async () => {
    answers['POST /orders'] = [ok(FREE_FIRE_ORDER, 201)];
    answers[ORDER_URL] = [ok({ data: FREE_FIRE_ORDER })];
    await chooseFreeFire();

    screen.getByText('គណនីកម្ពុជា សិង្ហបុរី ម៉ាឡេស៊ី និងហ្វីលីពីន');
    expect(screen.queryByLabelText(km.fields.zoneId)).toBeNull();
    await user.type(screen.getByLabelText(km.player.uid), '1234567890');
    await click('button', km.player.check);
    expect(requestsTo('POST /freefire/lookup')[0].body).toEqual({ uid: '1234567890' });
    screen.getByText('FFPlayer7890');
    screen.getByText('តំបន់៖ កម្ពុជា');

    await click('button', km.player.confirm);
    await wait(0);
    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'freefire' });
    screen.getByText('Garena Free Fire');
    screen.getByText('1234567890');

    await click('radio', /ពេជ្រ 56 គ្រាប់/);
    await click('button', km.packages.pay);
    await wait(0);
    expect(requestsTo('POST /orders')[0].body).toEqual({
      game: 'freefire',
      package_id: 3,
      player_id: '1234567890',
      payment_method: 'bakong_khqr',
    });
    screen.getByTitle(km.payment.qr);
    screen.getByText('FFPlayer7890 - 1234567890');
    expect(requestsTo('POST /mlbb/lookup')).toHaveLength(0);
  });

  it('starts with the first game and keeps one game selected', async () => {
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    screen.getByText('គណនី Global និងកម្ពុជា');
    await click('radio', 'Mobile Legends: Bang Bang');

    expect(screen.getByRole('radio', { name: 'Mobile Legends: Bang Bang' }).checked).toBe(true);
    screen.getByLabelText(km.fields.zoneId);
  });

  it('forgets the ID and the player of the other game', async () => {
    await findPlayer();
    await click('radio', 'Garena Free Fire');

    expect(screen.queryByText('Player6789')).toBeNull();
    expect(screen.getByLabelText(km.player.uid).value).toBe('');
    await click('button', km.player.check);
    screen.getByText(km.player.playerIdRule);
    expect(screen.queryByText(km.player.zoneIdRule)).toBeNull();
    expect(requestsTo('POST /freefire/lookup')).toHaveLength(0);
  });

  it('opens the form of the same game again for a new order', async () => {
    answers[ORDER_URL] = [EXPIRED];
    await openSavedOrder(FREE_FIRE_ORDER);
    await click('checkbox', km.newOrder.notPaid);
    await click('button', km.newOrder.create);
    await wait(0);

    expect(screen.getByLabelText(km.player.uid).value).toBe('1234567890');
    screen.getByText('FFPlayer7890');
  });

  it('does not offer a game that it does not know', async () => {
    answers['GET /games'] = [ok({ games: [FREE_FIRE, { slug: 'pubg', name: 'PUBG', input_type: 'uid' }] })];
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);

    expect(screen.getAllByRole('radio')).toEqual([screen.getByRole('radio', { name: 'Garena Free Fire' })]);
    screen.getByLabelText(km.player.uid);
  });

  it('says on each card how the customer gets what they bought', async () => {
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);

    screen.getByRole('radio', { name: 'Mobile Legends: Bang Bang', description: km.games.direct });
    screen.getByRole('radio', { name: 'Garena Free Fire', description: km.games.direct });
    screen.getByRole('radio', { name: 'Roblox', description: km.games.code });
  });

  it('lists what a customer has to know about a gift card', async () => {
    const notice = 'Gift card code. You redeem it yourself at roblox.com/redeem';
    answers['GET /games'] = [ok({ games: [{ ...ROBLOX, region_notice: notice }] })];
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    await click('radio', 'Roblox Gift Card');

    const items = within(screen.getByRole('note')).getAllByRole('listitem');
    expect(items.map(({ textContent }) => textContent)).toEqual([
      'អ្នកទទួលបានលេខកូដកាត Roblox',
      'អ្នកបំពេញវាដោយខ្លួនឯងនៅ roblox.com/redeem',
    ]);
  });

  it('sells a Roblox gift card and shows the code after the payment', async () => {
    Object.assign(answers, {
      'GET /packages': [ok({ packages: [GIFT_CARD] })],
      'POST /orders': [ok(ROBLOX_ORDER, 201)],
      [ORDER_URL]: [GIFT_CARD_READY],
    });
    await fillGiftCardForm('Builder_KH');
    await click('checkbox', AGE);
    await click('button', km.roblox.chooseCard);
    await wait(0);
    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'roblox' });

    await click('radio', /កាត Roblox 1000 Robux/);
    screen.getByText('សរុប: $10.79 (43,200៛)');
    await click('button', km.packages.pay);
    await wait(0);
    expect(requestsTo('POST /orders')[0].body).toEqual({
      game: 'roblox',
      package_id: 25,
      player_id: 'Builder_KH',
      payment_method: 'bakong_khqr',
      age_verified: true,
    });

    screen.getByText(km.order.giftCardReady);
    screen.getByText('លេខកូដ៖ កាត Roblox 1000 Robux');
    expect(screen.getByTestId('pin').textContent).toBe('ABCD-1234-5678');
    expect(screen.getByRole('link', { name: 'roblox.com/redeem' }).getAttribute('href')).toBe('https://www.roblox.com/redeem');
    expect(localStorage.getItem('topupkh.active_order')).not.toContain('ABCD-1234-5678');
  });

  it('does not continue without the age and a possible username', async () => {
    await fillGiftCardForm('a_b_c');
    await click('button', km.roblox.chooseCard);

    screen.getByText(km.roblox.usernameRule);
    screen.getByText(km.roblox.ageRule(16));

    await user.clear(screen.getByLabelText(km.roblox.username));
    await user.type(screen.getByLabelText(km.roblox.username), 'Builder_KH');
    await click('button', km.roblox.chooseCard);
    screen.getByText(km.roblox.ageRule(16));
    expect(screen.queryByText(km.roblox.usernameRule)).toBeNull();
    expect(requestsTo('GET /packages')).toHaveLength(0);
  });

  it.each([
    ['the button', () => click('button', km.roblox.chooseCard)],
    ['the Enter key in the name', () => user.type(screen.getByLabelText(km.roblox.username), '{Enter}')],
    ['the Enter key on the button', () => user.type(screen.getByRole('button', { name: km.roblox.chooseCard }), '{Enter}', { skipClick: true })],
  ])('asks for the age when a customer continues with %s', async (_, submit) => {
    await fillGiftCardForm('Builder_KH');
    await submit();
    await wait(0);

    expect(screen.getByRole('alert').textContent).toBe(km.roblox.ageRule(16));
    expect(document.activeElement).toBe(screen.getByRole('checkbox', { name: AGE }));
    expect(document.activeElement.getAttribute('aria-invalid')).toBe('true');
    expect(requestsTo('GET /packages')).toHaveLength(0);

    await click('checkbox', AGE);
    expect(screen.queryByRole('alert')).toBeNull();
    await submit();
    await wait(0);
    expect(requestsTo('GET /packages')).toHaveLength(1);
  });

  it('continues with the Enter key in the checkbox, like every form of the browser', async () => {
    await fillGiftCardForm('Builder_KH');
    await click('checkbox', AGE);
    expect(document.activeElement).toBe(screen.getByRole('checkbox', { name: AGE }));
    await user.keyboard('{Enter}');
    await wait(0);

    expect(requestsTo('GET /packages')).toHaveLength(1);
  });

  it('shows the code again after a reload and keeps it until the customer has saved it', async () => {
    answers[ORDER_URL] = [GIFT_CARD_READY];
    await openSavedOrder(ROBLOX_ORDER);
    expect(screen.getByTestId('pin').textContent).toBe('ABCD-1234-5678');
    expect(screen.getByRole('button', { name: km.newOrder.buyAgain }).disabled).toBe(true);

    await click('checkbox', km.giftCard.saved);
    await click('button', km.newOrder.buyAgain);
    await wait(0);
    expect(screen.getByLabelText(km.roblox.username).value).toBe('Builder_KH');
    expect(screen.getByRole('checkbox', { name: AGE }).getAttribute('aria-checked')).toBe('false');
  });

  it('sends a customer to the support when an admin has completed the order without a code', async () => {
    answers[ORDER_URL] = [ok({ data: { order_number: ORDER_NUMBER, status: 'completed', delivered_pin: null } })];
    await openSavedOrder(ROBLOX_ORDER);

    expect(screen.getByRole('alert').textContent).toBe(km.giftCard.notHere);
    expect(screen.queryByTestId('pin')).toBeNull();
    await click('button', km.newOrder.buyAgain);
    await wait(0);
    screen.getByLabelText(km.roblox.username);
  });

  it('explains that a gift card is out of stock', async () => {
    answers['GET /packages'] = [ok({ packages: [GIFT_CARD] })];
    answers['POST /orders'] = [fail(422, 'PIN_OUT_OF_STOCK')];
    await fillGiftCardForm('Builder_KH');
    await click('checkbox', AGE);
    await click('button', km.roblox.chooseCard);
    await wait(0);
    await click('radio', /កាត Roblox 1000 Robux/);
    await click('button', km.packages.pay);
    await wait(0);

    expect(screen.getByRole('alert').textContent).toBe(km.errors.PIN_OUT_OF_STOCK);
  });

  it('shows no notice about Robux when only gift cards are sold', async () => {
    answers['GET /packages'] = [ok({ packages: [{ ...GIFT_CARD, delivery_type: 'pin_stock' }] })];
    await fillGiftCardForm('Builder_KH');
    await click('checkbox', AGE);
    await click('button', km.roblox.chooseCard);
    await wait(0);

    screen.getByRole('radio', { name: /កាត Roblox 1000 Robux/ });
    expect(screen.queryByRole('note')).toBeNull();
  });

  it('waits calmly for Robux, and then tells where they are instead of showing a code', async () => {
    answers[ORDER_URL] = [ok({ data: { ...ROBUX_ORDER, status: 'processing', payment: undefined } }), COMPLETED];
    await openSavedOrder(ROBUX_ORDER);
    screen.getByText(km.order.paid);
    expect(screen.getByText(new RegExp(km.robux.pending)).textContent).toContain(km.order.dontOrderAgain);

    await wait(5);
    screen.getByText(km.order.completed);
    screen.getByText(`${km.order.completedText('100 Robux', 'Builder')} ${km.robux.pending}`);
    expect(screen.queryByTestId('pin')).toBeNull();
  });

  it('does not say that Robux are late when they need more than some minutes', async () => {
    answers[ORDER_URL] = [ok({ data: { ...ROBUX_ORDER, status: 'processing', payment: undefined } })];
    await openSavedOrder(ROBUX_ORDER);
    await wait(6 * 60);

    expect(screen.queryByText(km.order.delayed)).toBeNull();
    expect(screen.queryByText(en.sending('100 Robux'))).toBeNull();
    screen.getByText(new RegExp(km.robux.pending));
    screen.getByRole('button', { name: km.payment.checkAgain });
  });

  it('lets the customer try again when the games cannot be loaded', async () => {
    answers['GET /games'] = [OFFLINE, ok(GAMES)];
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    expect(screen.getByRole('alert').textContent).toContain(km.errors.NETWORK_ERROR);

    await click('button', km.common.tryAgain);
    await wait(0);
    screen.getByLabelText(km.fields.userId);
  });
});

describe('help on every step', () => {
  const findLink = () => screen.getByRole('link', { name: km.support.contact });

  it('links to the support, and writes the number and the amount of an order into the message', async () => {
    vi.stubEnv('VITE_SUPPORT_URL', 'https://support.test/topupkh');
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    expect(findLink().getAttribute('href')).toBe('https://support.test/topupkh');
    cleanup();

    await choosePackage();
    expect(findLink().getAttribute('href')).toBe('https://support.test/topupkh');

    await click('button', km.packages.pay);
    await wait(0);
    const [address, message] = findLink().getAttribute('href').split('?text=');
    expect(address).toBe('https://support.test/topupkh');
    expect(message).not.toContain('+');
    expect(decodeURIComponent(message)).toBe(km.support.message(ORDER_NUMBER, '$0.99 / 4,000៛'));
    expect(message).not.toContain(PUBLIC_TOKEN);
    expect(document.body.textContent).toContain(km.support.sendNumber);
    expect(document.body.textContent).not.toContain(km.support.refundPolicy);
  });

  it('links to the owner without an address', async () => {
    vi.stubEnv('VITE_SUPPORT_URL', '');
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    expect(findLink().getAttribute('href')).toBe('https://t.me/devith_virgo');
  });

  it.each([
    ['failed after the payment', FAILED, true],
    ['is unclear', MANUAL_REVIEW, true],
    ['was never paid', EXPIRED, false],
    ['is unknown', fail(404, 'ORDER_NOT_FOUND'), false],
  ])('has one button with the number of an order that %s, and the refund policy only after a payment', async (_, answer, hasPolicy) => {
    vi.stubEnv('VITE_SUPPORT_URL', '');
    answers[ORDER_URL] = [answer];
    await openSavedOrder();

    expect(findLink().getAttribute('href')).toBe(
      `https://t.me/devith_virgo?text=${encodeURIComponent(km.support.message(ORDER_NUMBER, '$0.99 / 4,000៛'))}`,
    );
    // With the exception, so that it does not contradict `km.robloxAccount.rules`.
    const policy = /វេរប្រាក់សងវិញគ្រប់ចំនួន.*\(លើកលែងតែករណីអតិថិជនបញ្ចូលឈ្មោះ ឬ ID គណនីខុស ហើយប្រព័ន្ធបានផ្ទេរជោគជ័យរួចរាល់\)។$/;
    expect(screen.queryAllByText(policy)).toHaveLength(hasPolicy ? 1 : 0);
  });

  it('moves the focus to a new step, so that keyboards and screen readers do not start at the top again', async () => {
    const findStep = (number) => screen.getByRole('region', { name: km.checkout.steps[number - 1] });
    await findPlayer();
    expect(document.activeElement).not.toBe(findStep(1));

    await click('button', km.player.confirm);
    await wait(0);
    expect(document.activeElement).toBe(findStep(2));

    await click('radio', /ពេជ្រ 56 គ្រាប់/);
    await click('button', km.packages.pay);
    await wait(0);
    expect(document.activeElement).toBe(findStep(3));
  });
});

describe('steps', () => {
  const readSteps = () =>
    within(screen.getByRole('list', { name: km.checkout.stepsLabel }))
      .getAllByRole('listitem')
      .map((item) => [item.textContent, item.getAttribute('aria-current')]);

  it('are marked as done, and only the current one is on the page', async () => {
    const [first, second, third] = km.checkout.steps;
    await findPlayer();
    expect(readSteps()).toEqual([
      [`1. ${first}`, 'step'],
      [`2. ${second}`, null],
      [`3. ${third}`, null],
    ]);

    await click('button', km.player.confirm);
    await wait(0);
    expect(readSteps()).toEqual([
      [`1. ${first} ${km.checkout.stepDone}`, null],
      [`2. ${second}`, 'step'],
      [`3. ${third}`, null],
    ]);
    expect(screen.queryByLabelText(km.fields.userId)).toBeNull();
    expect(screen.getAllByRole('region')).toHaveLength(1);
  });

  it('go back with the back button of the phone, and an open order stays on the screen', async () => {
    const router = createMemoryRouter([{ path: '/', element: <CheckoutPage /> }]);
    const goBack = () => act(() => router.navigate(-1));
    render(<RouterProvider router={router} />);
    await wait(0);
    await user.click(screen.getByLabelText(km.fields.userId));
    await user.paste('123456789 (1234)');
    await click('button', km.player.check);
    await click('button', km.player.confirm);
    await wait(0);
    screen.getByRole('radio', { name: /ពេជ្រ 56 គ្រាប់/ });

    await goBack();
    await wait(0);
    expect(screen.getByLabelText(km.fields.userId).value).toBe('123456789');

    await click('button', km.player.confirm);
    await wait(0);
    await click('radio', /ពេជ្រ 56 គ្រាប់/);
    await click('button', km.packages.pay);
    await wait(0);
    await goBack();
    await wait(0);
    screen.getByTitle(km.payment.qr);
  });

  // jsdom has neither media queries nor animations. The other tests run without both.
  it.each([
    ['come in with a movement', true],
    ['stand still for customers who turned animations off', false],
  ])('%s', async (_, isMotionAllowed) => {
    const animate = vi.fn(() => ({ cancel() {}, commitStyles() {} }));
    const list = { matches: isMotionAllowed, addEventListener() {}, removeEventListener() {} };
    vi.stubGlobal('matchMedia', () => list);
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null);
    Element.prototype.animate = animate;

    await findPlayer();
    animate.mockClear();
    await click('button', km.player.confirm);
    await wait(0);
    delete Element.prototype.animate;

    screen.getByRole('radio', { name: /ពេជ្រ 56 គ្រាប់/ });
    expect(animate.mock.calls.some(([keyframes]) => 'transform' in keyframes)).toBe(isMotionAllowed);
  });
});

// jsdom has no layout, so nothing here notices a page that is wider than the screen.
describe('on a phone', () => {
  const tap = (role, name) => user.pointer({ keys: '[TouchA]', target: screen.getByRole(role, { name }) });

  const fill = async (label, text) => {
    await tap('textbox', label);
    await user.keyboard(text);
  };

  it.each([
    {
      game: MLBB,
      order: ORDER,
      confirmPlayer: async () => {
        await fill(km.fields.userId, '123456789');
        await fill(km.fields.zoneId, '1234');
        await tap('button', km.player.check);
        await tap('button', km.player.confirm);
      },
    },
    {
      game: FREE_FIRE,
      order: FREE_FIRE_ORDER,
      confirmPlayer: async () => {
        await fill(km.player.uid, '1234567890');
        await tap('button', km.player.check);
        await tap('button', km.player.confirm);
      },
    },
    {
      game: ROBLOX,
      order: ROBLOX_ORDER,
      confirmPlayer: async () => {
        await tap('radio', 'Roblox Gift Card');
        await fill(km.roblox.username, 'Builder_KH');
        await tap('checkbox', AGE);
        await tap('button', km.roblox.chooseCard);
      },
    },
  ])('$game.name is sold by taps only', async ({ game, order, confirmPlayer }) => {
    answers['GET /packages'] = [ok({ packages: [...PACKAGES.packages, GIFT_CARD] })];
    answers['POST /orders'] = [ok(order, 201)];
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);

    await tap('radio', game.name);
    await confirmPlayer();
    await wait(0);
    await tap('radio', game === ROBLOX ? /កាត Roblox 1000 Robux/ : /ពេជ្រ 56 គ្រាប់/);
    await tap('button', km.packages.pay);
    await wait(0);

    expect(requestsTo('POST /orders')[0].body).toMatchObject({ game: game.slug, player_id: order.player_id });
    screen.getByTitle(km.payment.qr);
  });

  it('opens the number keyboard for an ID and fits the page to the screen', async () => {
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);

    expect(screen.getByLabelText(km.fields.userId).getAttribute('inputmode')).toBe('numeric');
    expect(screen.getByLabelText(km.fields.zoneId).getAttribute('inputmode')).toBe('numeric');
    expect(page).toContain('<meta name="viewport" content="width=device-width, initial-scale=1.0" />');
  });
});

describe('copy buttons', () => {
  const COPY_NUMBER = `${km.copy.copy} ${km.fields.orderNumber}`;

  /** Clicks a copy button and returns the text for screen readers next to it. */
  const copy = async (name) => {
    const button = screen.getByRole('button', { name });
    await user.click(button);
    await wait(0);

    return within(button.parentElement).getByRole('status').textContent;
  };

  it.each([
    ['the order number', ORDER, PENDING, COPY_NUMBER, ORDER_NUMBER],
    ['the KHQR text', ORDER, PENDING, km.payment.copyText, 'MOCK-KHQR'],
    ['the gift card code', ROBLOX_ORDER, GIFT_CARD_READY, km.giftCard.copy, 'ABCD-1234-5678'],
  ])('copy %s and say so for a moment', async (_, order, answer, name, text) => {
    answers[ORDER_URL] = [answer];
    await openSavedOrder(order);

    expect(await copy(name)).toBe(km.copy.copied);
    expect(await navigator.clipboard.readText()).toBe(text);
    screen.getByRole('button', { name: km.copy.copied });

    await wait(3);
    screen.getByRole('button', { name });
    expect(screen.queryByText(km.copy.copied)).toBeNull();
  });

  it('copy a receipt of a completed order, but never the gift card code in it', async () => {
    answers[ORDER_URL] = [GIFT_CARD_READY];
    await openSavedOrder(ROBLOX_ORDER);
    screen.getByText('ABCD-1234-5678');

    expect(await copy(km.order.copyReceipt)).toBe(km.copy.copied);
    expect((await navigator.clipboard.readText()).split('\n')).toEqual([
      `${km.fields.orderNumber}៖ ${ORDER_NUMBER}`,
      `${km.fields.game}៖ Roblox`,
      `${km.fields.package}៖ កាត Roblox 1000 Robux`,
      `${km.fields.player}៖ Builder_KH`,
      `${km.fields.amount}៖ $0.99 / 4,000៛`,
      `${km.fields.reference}៖ REF-1`,
    ]);
  });

  it('offer no receipt before the order is completed', async () => {
    await openSavedOrder();

    screen.getByRole('button', { name: COPY_NUMBER });
    expect(screen.queryByRole('button', { name: km.order.copyReceipt })).toBeNull();
  });

  it('tell what to do when the browser refuses, and work again later', async () => {
    await openSavedOrder();
    const writeText = vi.spyOn(navigator.clipboard, 'writeText').mockRejectedValueOnce(new Error('NotAllowedError'));

    expect(await copy(COPY_NUMBER)).toBe(km.copy.failed);
    expect(screen.queryByRole('button', { name: km.copy.copied })).toBeNull();

    expect(await copy(COPY_NUMBER)).toBe(km.copy.copied);
    expect(writeText).toHaveBeenCalledTimes(2);
  });

  it('do not break the page on http, where the browser has no clipboard', async () => {
    await openSavedOrder();
    vi.spyOn(navigator, 'clipboard', 'get').mockReturnValue(undefined);

    expect(await copy(km.payment.copyText)).toBe(km.payment.copyTextFailed);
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

    screen.getByText(km.order.checking);
    expect(screen.queryByTitle(km.payment.qr)).toBeNull();

    await act(async () => answerPoll());
    screen.getByText(km.order.paid);
    expect(screen.queryByTitle(km.payment.qr)).toBeNull();
  });

  it.each([
    ['ABA Pay', 'aba_khqr', 'ABA PAY', km.abaPay, en.waitingForAba],
    ['a Bakong KHQR', 'bakong', 'KHQR', km.payment, en.waiting],
    ['a Bakong KHQR of AnajakPay', 'anajakpay', 'KHQR', km.payment, en.waiting],
  ])('has the look and the instructions of %s', async (_, method, title, texts, english) => {
    const payment = { ...ORDER.payment, method };
    answers[ORDER_URL] = [ok({ data: { ...ORDER, public_token: undefined, payment } })];
    await openSavedOrder({ ...ORDER, payment });
    await wait(4);

    screen.getByText(title);
    screen.getByText(texts.scan);
    texts.samePhone.forEach((instruction) => screen.getByText(instruction));
    screen.getByText(texts.otherPhone);
    screen.getByText(english);
    screen.getByTitle(km.payment.qr);
    screen.getByText('$0.99');
    screen.getByRole('timer');
  });

  it('opens the ABA app with the link of an ABA Pay order, and still draws the QR', async () => {
    const deeplink = 'abamobilebank://ababank.com?type=payway&qrcode=MOCK-KHQR';
    const payment = { ...ORDER.payment, method: 'aba_khqr', deeplink_url: deeplink };
    answers[ORDER_URL] = [ok({ data: { ...ORDER, public_token: undefined, payment } })];
    await openSavedOrder({ ...ORDER, payment });

    expect(screen.getByRole('link', { name: km.abaPay.openApp }).getAttribute('href')).toBe(deeplink);
    screen.getByText(km.abaPay.samePhoneWithApp[0]);
    expect(screen.queryByText(km.abaPay.samePhone[0])).toBeNull();
    screen.getByTitle(km.payment.qr);
  });

  it.each([
    ['ABA Pay without a link', 'aba_khqr', null],
    ['a Bakong KHQR', 'bakong', 'https://link.test/pay'],
    ['a Bakong KHQR of AnajakPay', 'anajakpay', 'https://link.test/pay'],
  ])('has no button for the ABA app with %s', async (_, method, deeplink) => {
    const payment = { ...ORDER.payment, method, deeplink_url: deeplink };
    answers[ORDER_URL] = [ok({ data: { ...ORDER, public_token: undefined, payment } })];
    await openSavedOrder({ ...ORDER, payment });

    screen.getByTitle(km.payment.qr);
    expect(screen.queryByRole('link', { name: km.abaPay.openApp })).toBeNull();
    screen.getByText((method === 'aba_khqr' ? km.abaPay : km.payment).samePhone[1]);
  });

  it('starts over when the saved order has no token', async () => {
    await openSavedOrder({ ...ORDER, public_token: undefined });

    screen.getByLabelText(km.fields.userId);
    expect(requests.map(({ url }) => url)).toEqual(['GET /games']);
  });

  it('warns against paying twice before it offers a new order', async () => {
    answers[ORDER_URL] = [EXPIRED];
    await openSavedOrder();

    screen.getByText(km.order.expired);
    screen.getByText(km.newOrder.dontPayTwice);
    expect(screen.queryByTitle(km.payment.qr)).toBeNull();
    const button = screen.getByRole('button', { name: km.newOrder.create });
    expect(button.disabled).toBe(true);

    await click('checkbox', km.newOrder.notPaid);
    await user.click(button);
    await wait(0);
    expect(screen.getByLabelText(km.fields.userId).value).toBe('123456789');
    expect(localStorage).toHaveLength(0);
    expect(requestsTo('POST /orders')).toHaveLength(0);
  });

  it('gets a new KHQR for the same player and package after the old one expired, also after a reload', async () => {
    const renewed = { ...ORDER, public_token: 'new-token', order_number: 'TKH-20250101-0002' };
    answers[ORDER_URL] = [EXPIRED];
    answers['GET /orders/t/new-token'] = [ok({ data: { ...renewed, public_token: undefined } })];
    answers['POST /orders'] = [ok(ORDER, 201), fail(503, 'PAYMENT_UNAVAILABLE'), ok(renewed, 201)];
    await choosePackage();
    await click('button', km.packages.pay);
    await wait(0);
    cleanup();
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);

    const button = screen.getByRole('button', { name: km.newOrder.renew });
    expect(button.disabled).toBe(true);
    await click('checkbox', km.newOrder.notPaid);
    await user.click(button);
    await wait(0);
    expect(screen.getByRole('alert').textContent).toBe(km.errors.PAYMENT_UNAVAILABLE);

    await user.dblClick(screen.getByRole('button', { name: km.newOrder.renew }));
    await wait(0);
    screen.getByTitle(km.payment.qr);
    screen.getByText('TKH-20250101-0002');
    screen.getByText('Mobile Legends: Bang Bang');
    expect(document.activeElement).toBe(screen.getByRole('region', { name: km.checkout.steps[2] }));
    expect(JSON.parse(localStorage.getItem('topupkh.active_order')).order_number).toBe('TKH-20250101-0002');

    const [first, second, third, ...others] = requestsTo('POST /orders');
    expect(others).toEqual([]);
    expect(second.body).toEqual(first.body);
    expect(second.idempotencyKey).not.toBe(first.idempotencyKey);
    expect(third.idempotencyKey).toBe(second.idempotencyKey);
  });

  it('lets the customer choose another player or package after the KHQR expired', async () => {
    answers[ORDER_URL] = [EXPIRED];
    await choosePackage();
    await click('button', km.packages.pay);
    await wait(0);
    await click('checkbox', km.newOrder.notPaid);
    await click('button', km.newOrder.change);
    await wait(0);

    expect(screen.getByLabelText(km.fields.userId).value).toBe('123456789');
    expect(requestsTo('POST /orders')).toHaveLength(1);
  });

  it('tells a customer whose paid order failed that we have the money, and never asks for "I have not paid"', async () => {
    answers[ORDER_URL] = [FAILED];
    await openSavedOrder();

    screen.getByText(km.order.failedText);
    expect(screen.queryByRole('checkbox', { name: km.newOrder.notPaid })).toBeNull();
    expect(screen.queryByRole('button', { name: km.newOrder.renew })).toBeNull();

    await click('checkbox', km.newOrder.numberSaved);
    await click('button', km.newOrder.create);
    await wait(0);
    screen.getByLabelText(km.fields.userId);
  });

  it('notices a late payment of an expired order', async () => {
    answers[ORDER_URL] = [EXPIRED, MANUAL_REVIEW];
    await openSavedOrder();
    await wait(3);

    screen.getByText(km.order.reviewText);
    screen.getByText(km.order.dontOrderAgain);
    expect(screen.queryByRole('button', { name: km.newOrder.create })).toBeNull();

    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(2);
    await click('button', km.payment.checkAgain);
    expect(requestsTo(ORDER_URL)).toHaveLength(3);
  });

  it('shows only the time that is left when a repeated request gets an order from 20 minutes ago', async () => {
    answers['POST /orders'] = [{ ...ok(ORDER), headers: { date: 'Wed, 01 Jan 2025 12:20:00 GMT' } }];
    await choosePackage();
    await click('button', km.packages.pay);
    await wait(0);
    expect(secondsLeft()).toBeGreaterThan(9 * 60 + 50);
    expect(secondsLeft()).toBeLessThanOrEqual(10 * 60);
  });

  it('counts down to the time that the server sent, also after a reload', async () => {
    const payment = { ...ORDER.payment, expires_at: '2025-01-01T12:15:00Z' };
    answers['POST /orders'] = [ok({ ...ORDER, payment }, 201)];
    await choosePackage();
    await click('button', km.packages.pay);
    await wait(0);
    const atStart = secondsLeft();
    expect(atStart).toBeGreaterThan(14 * 60 + 50);
    expect(atStart).toBeLessThanOrEqual(15 * 60);

    await wait(10);
    const afterTenSeconds = secondsLeft();
    expect(atStart - afterTenSeconds).toBeGreaterThanOrEqual(9);
    expect(atStart - afterTenSeconds).toBeLessThanOrEqual(12);

    cleanup();
    await wait(60);
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await wait(0);
    expect(afterTenSeconds - secondsLeft()).toBeGreaterThanOrEqual(59);
    expect(afterTenSeconds - secondsLeft()).toBeLessThanOrEqual(63);
  });

  it('asks again 3 seconds after each answer, until the order is delivered', async () => {
    const PROCESSING = ok({ data: { ...PAID.data.data, status: 'processing' } });
    answers[ORDER_URL] = [PENDING, PAID, PROCESSING, COMPLETED];
    await openSavedOrder();
    await wait(0.5);

    for (const count of [1, 2, 3]) {
      await wait(2);
      expect(requestsTo(ORDER_URL)).toHaveLength(count);
      await wait(1);
      expect(requestsTo(ORDER_URL)).toHaveLength(count + 1);
    }

    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(4);
  });

  it('stops asking when the customer leaves the page', async () => {
    await openSavedOrder();
    cleanup();

    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(1);
  });

  it.each([
    [
      'a top-up',
      { ...ORDER, delivery_type: 'api_direct' },
      COMPLETED,
      en.sending('56 Diamonds'),
      ['កំពុងផ្ញើទៅ Player6789', 'អ្នកទទួលបាន ពេជ្រ 56 គ្រាប់'],
    ],
    ['Robux', ROBUX_ORDER, COMPLETED, en.sending('100 Robux'), ['កំពុងផ្ញើទៅ Builder', 'អ្នកទទួលបាន 100 Robux']],
    [
      'a gift card',
      { ...ROBLOX_ORDER, delivery_type: 'pin_stock' },
      GIFT_CARD_READY,
      en.preparingCode,
      [km.order.preparingCode, 'អ្នកទទួលបាន កាត Roblox 1000 Robux'],
    ],
  ])('leads through the three stages of %s', async (_, order, delivered, english, [sending, willReceive]) => {
    const answer = (status) => ok({ data: { ...order, public_token: undefined, status } });
    const englishLine = () => screen.getByText((_text, { lang }) => lang === 'en').textContent;
    answers[ORDER_URL] = [answer('pending_payment'), answer('paid'), answer('processing'), delivered];
    await openSavedOrder(order);

    screen.getByTitle(km.payment.qr);
    screen.getByRole('timer');
    expect(englishLine()).toBe('Waiting for Bakong scan...');

    for (const seconds of [3.5, 3]) {
      await wait(seconds);
      screen.getByText(km.order.paid);
      expect(englishLine()).toBe(english);
      const steps = within(screen.getByRole('list', { name: km.order.progress })).getAllByRole('listitem');
      expect(steps.map((step) => [step.textContent, step.getAttribute('aria-current')])).toEqual([
        [`${km.order.received} ${km.checkout.stepDone}`, null],
        [sending, 'step'],
        [willReceive, null],
      ]);
    }

    await wait(3);
    expect(englishLine()).toBe('Delivered!');
    screen.getByText(km.order.summary);
    expect(screen.queryByTestId('pin')?.textContent).toBe(delivered.data.data.delivered_pin);
    expect(screen.queryByRole('list', { name: km.order.progress })).toBeNull();
  });

  it('only warns 1 minute before the end of a KHQR that lives 3 minutes', async () => {
    const order = { ...ORDER, payment: { ...ORDER.payment, method: 'anajakpay', expires_at: '2025-01-01T12:03:00Z' } };
    const warnings = () => [5, 1].filter((minutes) => screen.queryByText(km.payment.almostOver(minutes)));
    const isRed = () => screen.getByRole('timer').closest('.text-destructive') !== null;
    answers[ORDER_URL] = [ok({ data: order })];
    await openSavedOrder(order, 3);
    expect(warnings()).toEqual([]);
    expect(isRed()).toBe(false);

    await wait(2 * 60 + 5);
    expect(warnings()).toEqual([1]);
    expect(isRed()).toBe(true);
  });

  it('warns screen readers 5 minutes and 1 minute before the end, and does not read every second', async () => {
    await openSavedOrder(ORDER, 6);
    const warning = (minutes) => screen.queryByText(km.payment.almostOver(minutes));
    expect(warning(5)).toBeNull();

    await wait(2 * 60);
    expect(warning(5).getAttribute('role')).toBe('status');
    expect(screen.getByRole('timer').closest('[role=status], [role=alert], [aria-live]')).toBeNull();

    await wait(3 * 60 + 30);
    expect(warning(5)).toBeNull();
    expect(warning(1).getAttribute('role')).toBe('status');
  });

  it('hides the QR when the time is over, even before the server answers', async () => {
    answers[ORDER_URL] = [PENDING, OFFLINE];
    await openSavedOrder();
    screen.getByRole('button', { name: km.payment.copyText });
    await wait(30 * 60);

    expect(screen.queryByTitle(km.payment.qr)).toBeNull();
    expect(screen.queryByRole('button', { name: km.payment.copyText })).toBeNull();
    screen.getByText(km.payment.timeOver);
  });

  it('stops polling 5 minutes after the QR expired', async () => {
    await openSavedOrder();
    await wait(30 * 60);
    answers[ORDER_URL] = [EXPIRED];
    await wait(4 * 60);
    screen.getByText(new RegExp(km.order.lateCheck));

    await wait(2 * 60);
    expect(screen.queryByText(new RegExp(km.order.lateCheck))).toBeNull();
    const count = requestsTo(ORDER_URL).length;
    await wait(10 * 60);
    expect(requestsTo(ORDER_URL)).toHaveLength(count);
  });

  it('stops polling 5 minutes after the payment and still says not to pay again', async () => {
    answers[ORDER_URL] = [PAID];
    await openSavedOrder();
    await wait(5 * 60 + 5);

    screen.getByText(km.order.delayed);
    screen.getByText(km.order.dontOrderAgain);
    const count = requestsTo(ORDER_URL).length;
    await wait(60);
    expect(requestsTo(ORDER_URL)).toHaveLength(count);
  });

  it('keeps polling when the connection is lost', async () => {
    answers[ORDER_URL] = [PENDING, OFFLINE, PAID];
    await openSavedOrder();
    await wait(3);
    expect(screen.getByRole('alert').textContent).toBe(
      `${km.errors.NETWORK_ERROR} ${km.payment.keepTrying} ${km.payment.dontPayAgain}`,
    );

    await wait(3);
    screen.getByText(km.order.paid);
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

    screen.getByText(km.order.missing);
    screen.getByText(km.newOrder.dontPayTwice);
    expect(requestsTo(ORDER_URL)).toHaveLength(1);
  });

  it('shows the QR image of the gateway and falls back to the QR text', async () => {
    answers[ORDER_URL] = [ok({ data: { ...ORDER, payment: { ...ORDER.payment, qr_image_url: 'https://qr.test/1.png' } } })];
    await openSavedOrder();
    const image = screen.getByRole('img', { name: km.payment.qr });
    expect(image.getAttribute('src')).toBe('https://qr.test/1.png');

    act(() => image.dispatchEvent(new Event('error')));
    screen.getByTitle(km.payment.qr);
  });
});
