import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import client from '../../api/client';
import km from '../../locales/km';
import { createFakeApi, fail, OFFLINE, ok } from '../../testing/fakeApi';
import PackageStep from './PackageStep';

const ROBLOX = { slug: 'roblox', name: 'Roblox' };
const ROBUX_PLAYER = { name: 'Builder', playerId: 'Builder_KH', deliveryType: 'api_direct' };
const GIFT_CARD_PLAYER = { name: 'Builder_KH', playerId: 'Builder_KH', ageVerified: true };

const PRICE = { sell_price_usd: '1.20', sell_price_khr: 4800, badge_note: null, delivery_time: '5-60 seconds' };
const PACKAGES = [
  ...[100, 500, 1000].map((count) => ({
    id: count,
    name: `${count} Robux`,
    sku: `robux_viaid:${count}`,
    delivery_type: 'api_direct',
    ...PRICE,
  })),
  { id: 25, name: '1000 Robux Gift Card', sku: 'RBX-PIN-1000 Robux', delivery_type: 'pin_stock', ...PRICE },
];
const stock = (changes) =>
  ok({
    available_robux: 500,
    status: 'low_stock',
    updated_at: '2026-12-29T03:15:00Z',
    is_live: true,
    ...changes,
  });

const STOCK = 'GET /stock/roblox';
const STOCK_LABELS = Object.values(km.liveStock);

let answers;
let requests;
let user;
let visibility;
let onOrderCreated;

const requestsTo = (url) => requests.filter((request) => request.url === url);
const wait = (seconds) => act(() => vi.advanceTimersByTimeAsync(seconds * 1000));
const getPackage = (name) => screen.getByRole('radio', { name });
const getPayButton = () => screen.getByRole('button', { name: km.packages.pay });
const pay = async () => {
  await user.click(getPayButton());
  await wait(0);
};
const setVisibility = (state) => {
  visibility.mockReturnValue(state);
  act(() => document.dispatchEvent(new Event('visibilitychange')));
};

const openPackages = async (player = ROBUX_PLAYER, game = ROBLOX) => {
  const page = render(<PackageStep game={game} player={player} onBack={vi.fn()} onOrderCreated={onOrderCreated} />);
  await wait(0);

  return page;
};

beforeEach(() => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
  onOrderCreated = vi.fn();
  user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
  answers = {
    'GET /packages': [ok({ packages: PACKAGES })],
    'POST /orders': [ok({ order_number: 'TKH-20250101-0001' }, 201)],
    [STOCK]: [stock()],
  };
  ({ adapter: client.defaults.adapter, requests } = createFakeApi(answers));
});

afterEach(() => {
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe('live stock of Robux', () => {
  it.each(['in_stock', 'low_stock', 'out_of_stock'])('says %s in words', async (status) => {
    answers[STOCK] = [stock({ status, available_robux: status === 'out_of_stock' ? 0 : 1000 })];
    await openPackages();

    const heading = screen.getByRole('heading', { name: km.packages.choose });
    within(heading.parentElement).getByText(km.liveStock[status]);
    expect(PACKAGES.slice(0, 3).map(({ name }) => getPackage(new RegExp(`^${name}`)).disabled)).toEqual(
      Array(3).fill(status === 'out_of_stock'),
    );
  });

  it('closes only the packages that are larger than the stock', async () => {
    await openPackages();

    expect(getPackage(/^100 Robux/).disabled).toBe(false);
    expect(getPackage(/^500 Robux/).disabled).toBe(false);
    const large = getPackage(/^1000 Robux/);
    expect(large.disabled).toBe(true);
    within(large.closest('label')).getByText(km.liveStock.out_of_stock);
    expect(screen.getAllByText(km.liveStock.out_of_stock)).toHaveLength(1);
  });

  it('closes a package that no single seller can send, although the whole stock is larger', async () => {
    answers[STOCK] = [stock({ status: 'in_stock', available_robux: 14500, max_order_robux: 500 })];
    await openPackages();

    expect([/^100 Robux/, /^500 Robux/, /^1000 Robux/].map((name) => getPackage(name).disabled)).toEqual([false, false, true]);
  });

  it('keeps the amounts on sale that can still be delivered while the pool is empty', async () => {
    answers[STOCK] = [stock({ available_robux: 0, max_order_robux: 0, also_available: [500] })];
    await openPackages();

    expect([/^100 Robux/, /^500 Robux/, /^1000 Robux/].map((name) => getPackage(name).disabled)).toEqual([true, false, true]);
    await user.click(getPackage(/^500 Robux/));
    expect(getPayButton().disabled).toBe(false);
  });

  it.each([
    ['is not live', stock({ is_live: false, available_robux: 0, status: 'out_of_stock' })],
    ['cannot be loaded', fail(500, 'SERVER_ERROR')],
  ])('never stops a sale when it %s', async (_, answer) => {
    answers[STOCK] = [answer];
    await openPackages();

    STOCK_LABELS.forEach((label) => expect(screen.queryByText(label)).toBeNull());
    expect(screen.getAllByRole('radio').filter(({ disabled }) => disabled)).toEqual([]);
    await user.click(getPackage(/^1000 Robux/));
    expect(getPayButton().disabled).toBe(false);
  });

  it.each([
    ['gift cards', GIFT_CARD_PLAYER, ROBLOX, /^កាត Roblox 1000 Robux/],
    ['other games', { name: 'P', playerId: '123456789' }, { slug: 'mlbb', name: 'MLBB' }, /^100 Robux/],
  ])('is neither asked for nor used for %s', async (_, player, game, name) => {
    answers[STOCK] = [stock({ available_robux: 0, status: 'out_of_stock' })];
    await openPackages(player, game);
    await wait(240);

    expect(getPackage(name).disabled).toBe(false);
    expect(requestsTo(STOCK)).toHaveLength(0);
  });

  it('closes the pay button when the chosen package is gone', async () => {
    answers[STOCK] = [stock(), stock({ available_robux: 100 })];
    await openPackages();
    await user.click(getPackage(/^500 Robux/));
    expect(getPayButton().disabled).toBe(false);

    await wait(120);
    expect(screen.queryByRole('button', { name: km.packages.pay })).toBeNull();
    const button = screen.getByRole('button', { name: km.liveStock.out_of_stock });
    expect(button.disabled).toBe(true);
    await user.click(getPackage(/^100 Robux/));
    expect(getPayButton().disabled).toBe(false);
  });

  it('is asked for every 2 minutes, but not while nobody sees the page', async () => {
    const { unmount } = await openPackages();
    expect(requestsTo(STOCK)).toHaveLength(1);
    await wait(119);
    expect(requestsTo(STOCK)).toHaveLength(1);
    await wait(1);
    expect(requestsTo(STOCK)).toHaveLength(2);

    // Back after a short time: the number is still new.
    setVisibility('hidden');
    await wait(10);
    setVisibility('visible');
    await wait(0);
    expect(requestsTo(STOCK)).toHaveLength(2);

    setVisibility('hidden');
    await wait(5 * 60);
    expect(requestsTo(STOCK)).toHaveLength(2);
    setVisibility('visible');
    await wait(0);
    expect(requestsTo(STOCK)).toHaveLength(3);

    unmount();
    await wait(5 * 60);
    setVisibility('visible');
    expect(requestsTo(STOCK)).toHaveLength(3);
  });

  it('keeps the last answer when a request fails, but not for ever', async () => {
    answers[STOCK] = [stock(), OFFLINE];
    await openPackages();
    await wait(170);
    expect(getPackage(/^1000 Robux/).disabled).toBe(true);

    await wait(11);
    expect(getPackage(/^1000 Robux/).disabled).toBe(false);
    expect(screen.queryByText(km.liveStock.low_stock)).toBeNull();
  });
});

describe('payment method', () => {
  const ABA = { name: 'ABA Pay (KHQR)', description: km.paymentMethod.aba_khqr };
  const BAKONG = { name: 'Bakong KHQR', description: km.paymentMethod.bakong_khqr };
  const BOTH = ok({ packages: PACKAGES, payment_methods: ['aba_khqr', 'bakong_khqr'] });
  const orders = () => requestsTo('POST /orders').map(({ body, idempotencyKey }) => [body.payment_method, idempotencyKey]);

  it('is ABA Pay until the customer chooses the Bakong KHQR, which is another order', async () => {
    answers['GET /packages'] = [BOTH];
    answers['POST /orders'] = [OFFLINE];
    await openPackages();
    const group = within(screen.getByRole('radiogroup', { name: km.paymentMethod.title }));
    expect(group.getAllByRole('radio')).toHaveLength(2);
    expect(group.getByRole('radio', ABA).checked).toBe(true);
    await user.click(getPackage(/^100 Robux/));
    screen.getByText('សរុប: $1.20 (4,800៛)');
    await pay();
    await pay();

    await user.click(group.getByRole('radio', BAKONG));
    expect(group.getByRole('radio', ABA).checked).toBe(false);
    await pay();

    const [first, again, other] = orders();
    expect(first[0]).toBe('aba_khqr');
    expect(again).toEqual(first);
    expect(other[0]).toBe('bakong_khqr');
    expect(other[1]).not.toBe(first[1]);
  });

  it.each([
    ['the server leaves out ABA Pay', { payment_methods: ['bakong_khqr'] }],
    ['the server does not know the choice yet', {}],
  ])('is only the Bakong KHQR when %s', async (_, extra) => {
    answers['GET /packages'] = [ok({ packages: PACKAGES, ...extra })];
    await openPackages();
    expect(screen.queryByRole('radio', ABA)).toBeNull();
    expect(screen.getByRole('radio', BAKONG).checked).toBe(true);
    await user.click(getPackage(/^100 Robux/));
    await pay();

    expect(orders()[0][0]).toBe('bakong_khqr');
  });

  it('cannot change while the order is being created', async () => {
    answers['GET /packages'] = [BOTH];
    answers['POST /orders'] = [new Promise(() => {})];
    await openPackages();
    await user.click(getPackage(/^100 Robux/));
    await pay();

    expect(screen.getAllByRole('radio').filter(({ disabled }) => !disabled)).toEqual([]);
  });
});

describe('key of an order', () => {
  const keys = () => requestsTo('POST /orders').map(({ idempotencyKey }) => idempotencyKey);

  it('stays the same when the customer tries the same package again, and changes for another one', async () => {
    answers['POST /orders'] = [OFFLINE, fail(503, 'PAYMENT_UNAVAILABLE'), fail(503, 'PAYMENT_UNAVAILABLE'), ok({}, 200)];
    await openPackages();
    await user.click(getPackage(/^100 Robux/));
    await pay();
    expect(screen.getByText(km.errors.NETWORK_ERROR)).toBeTruthy();
    await pay();
    await user.click(getPackage(/^500 Robux/));
    await pay();
    await pay();

    const [first, again, other, otherAgain] = keys();
    expect(first).toMatch(/^[0-9a-f]{32}$/);
    expect(again).toBe(first);
    expect(other).toMatch(/^[0-9a-f]{32}$/);
    expect(other).not.toBe(first);
    expect(otherAgain).toBe(other);
    expect(onOrderCreated).toHaveBeenCalledTimes(1);
  });

  it('is replaced when the server knows it from another order', async () => {
    answers['POST /orders'] = [fail(409, 'IDEMPOTENCY_KEY_REUSED'), ok({}, 201)];
    await openPackages();
    await user.click(getPackage(/^100 Robux/));
    await pay();
    screen.getByText(km.errors.IDEMPOTENCY_KEY_REUSED);
    await pay();

    expect(new Set(keys()).size).toBe(2);
  });

  it('is sent after the CSRF cookie was fetched, also for a guest', async () => {
    await openPackages();
    await user.click(getPackage(/^100 Robux/));
    await pay();

    expect(requests.slice(-2).map(({ url }) => url)).toEqual(['GET /sanctum/csrf-cookie', 'POST /orders']);
  });
});
