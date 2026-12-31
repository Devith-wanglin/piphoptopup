import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import client from '../../../api/client';
import km from '../../../locales/km';
import { createFakeApi, fail, OFFLINE, ok } from '../../../testing/fakeApi';
import { stubModals } from '../../../testing/stubModals';
import CheckoutPage from '../CheckoutPage';

const ROUTES = ['instant_transfer', 'group_payout', 'gamepass'];
const ACCOUNT = {
  valid: true,
  user_id: 156,
  username: 'Builder_KH',
  display_name: 'Builder',
  avatar_url: null,
  account_age_days: 2018,
  account_age_years: 5,
};
const pkg = (id, name, sku, extra = {}) => ({
  id,
  name,
  sku,
  delivery_type: 'api_direct',
  delivery_time: '5-7 days',
  sell_price_usd: '0.95',
  sell_price_khr: 3800,
  badge_note: null,
  ...extra,
});
const PACKAGES = [
  pkg(1, '100 Robux', 'robux_viaid:100'),
  pkg(2, '100 Robux (Group Payout)', 'robux_group:100'),
  pkg(3, '1000 Robux (Group Payout)', 'robux_group:1000'),
  pkg(4, '100 Robux (Gamepass)', 'robux_gamepass:100', { gamepass_price_robux: 143 }),
  pkg(5, '1700 Robux (Gamepass)', 'robux_gamepass:1700', { gamepass_price_robux: 2429 }),
];
const LIVE = { updated_at: '2026-12-31T05:00:00Z', is_live: true };
const EMPTY = { ...LIVE, available_robux: 0, max_order_robux: 0, status: 'out_of_stock' };
const GROUP_STOCK = { ...LIVE, available_robux: 122280, max_order_robux: 50000, status: 'in_stock' };
const GAMEPASS_STOCK = { ...LIVE, available_robux: null, max_order_robux: 14206, status: 'in_stock' };
const INSTANT_STOCK = { ...LIVE, available_robux: 24512, max_order_robux: 5000, status: 'in_stock' };
const stock = (instant, group = GROUP_STOCK, gamepass = GAMEPASS_STOCK) =>
  ok({ ...instant, routes: { instant_transfer: instant, group_payout: group, gamepass } });
const NEW_MEMBER = {
  can_receive: false,
  max_robux: 0,
  waiting: [],
  to_join: [{ name: 'Style Savvy', url: 'https://www.roblox.com/communities/34241253', wait_days: 14, eligible_at: '2027-01-14T05:00:00Z' }],
};
const MEMBER = { can_receive: true, max_robux: 441, waiting: [], to_join: [] };
const ORDER = {
  public_token: '3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11',
  order_number: 'TKH-20261231-0001',
  status: 'pending_payment',
  game: 'roblox',
  package_name: '100 Robux (Gamepass)',
  delivery_type: 'api_direct',
  robux_route: 'gamepass',
  gamepass: { id: '777', price_robux: 143 },
  player_id: 'Builder_KH',
  zone_id: null,
  player_name: 'Builder',
  amount_usd: '0.95',
  amount_khr: 3800,
  payment: { method: 'bakong', qr_string: 'MOCK-KHQR', qr_image_url: null, expires_at: '2026-12-31T12:15:00Z' },
  created_at: '2026-12-31T12:00:00Z',
};
const POLL = `GET /orders/t/${ORDER.public_token}`;
const STOCK = 'GET /stock/roblox';
const GROUPS = 'POST /roblox/groups';

let answers;
let requests;
let user;

const requestsTo = (url) => requests.filter((request) => request.url === url);
const click = (role, name) => user.click(screen.getByRole(role, { name }));
const getRoute = (name) => screen.getByRole('radio', { name });
const getContinue = () => screen.getByRole('button', { name: km.packages.choose });
const getLink = () => screen.getByLabelText(km.gamepass.link);
const pay = () => click('button', km.packages.pay);

const openPage = async (robuxSend = { in_stock: true, routes: ROUTES, group_url: null }) => {
  answers['GET /games'] = [
    ok({ games: [{ slug: 'roblox', name: 'Roblox', input_type: 'username', region_notice: null, delivery_types: ['api_direct'], robux_send: robuxSend }] }),
  ];
  render(<CheckoutPage />, { wrapper: MemoryRouter });
  await screen.findByLabelText('USERNAME ROBLOX');
  await act(async () => {});
};
const findAccount = async (username = 'builder_kh') => {
  await user.clear(screen.getByLabelText('USERNAME ROBLOX'));
  await user.type(screen.getByLabelText('USERNAME ROBLOX'), username);
  await click('button', km.robloxAccount.check);
  await screen.findByRole('group', { name: km.robloxAccount.found });
};
const openGamepassPackage = async (name = /^100 Robux/) => {
  await openPage();
  await user.click(getRoute('Gamepass'));
  await findAccount();
  await user.click(screen.getByRole('checkbox'));
  await user.click(getContinue());
  await user.click(await screen.findByRole('radio', { name }));
};

// The pool is empty, but these amounts can still be delivered.
const REPLACED = { ...EMPTY, status: 'low_stock', also_available: [100, 400] };

beforeEach(() => {
  vi.stubGlobal('scrollTo', vi.fn());
  vi.stubGlobal('ResizeObserver', class {
    observe() {}
    unobserve() {}
    disconnect() {}
  });
  stubModals();
  localStorage.clear();
  user = userEvent.setup();
  answers = {
    [STOCK]: [stock(EMPTY)],
    'POST /roblox/lookup': [ok(ACCOUNT)],
    [GROUPS]: [ok(NEW_MEMBER)],
    'GET /packages': [ok({ packages: PACKAGES })],
    'POST /orders': [ok(ORDER, 201)],
    [POLL]: [ok({ data: ORDER })],
  };
  ({ adapter: client.defaults.adapter, requests } = createFakeApi(answers));
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('routes of Robux', () => {
  it('promise no seconds while Instant Transfer only has a slower way', async () => {
    answers[STOCK] = [stock(REPLACED)];
    await openPage();

    const { slowerTime, rule } = km.robuxRoutes.instant_transfer;
    await screen.findByRole('radio', { name: 'Instant Transfer', description: `${slowerTime} ${rule} ${km.liveStock.low_stock} ${km.robuxRoutes.maxPerOrder('400')}` });
    expect(screen.queryByText(/5–60/)).toBeNull();
  });

  it('say how long they take, what they need and what is left', async () => {
    await openPage();
    const about = (route) => `${km.robuxRoutes[route].time} ${km.robuxRoutes[route].rule}`;

    getRoute('Instant Transfer');
    screen.getByRole('radio', { name: 'Instant Transfer', description: `${about('instant_transfer')} ${km.liveStock.out_of_stock}` });
    screen.getByRole('radio', { name: 'Group Payout', description: `${about('group_payout')} ${km.liveStock.in_stock} ${km.robuxRoutes.available('122,280')}` });
    // Nobody knows how many Robux there are for gamepasses.
    screen.getByRole('radio', { name: 'Gamepass', description: `${about('gamepass')} ${km.liveStock.in_stock} ${km.robuxRoutes.maxPerOrder('14,206')}` });
  });

  it.each([
    ['Instant Transfer while it has stock', stock(INSTANT_STOCK), 'Instant Transfer'],
    ['a gamepass while Instant Transfer is empty', stock(EMPTY), 'Gamepass'],
    ['the group while the others are empty', stock(EMPTY, GROUP_STOCK, EMPTY), 'Group Payout'],
    ['Instant Transfer while nothing is known', fail(500, 'SERVER_ERROR'), 'Instant Transfer'],
  ])('start with %s', async (_, answer, name) => {
    answers[STOCK] = [answer];
    await openPage();

    await waitFor(() => expect(getRoute(name).checked).toBe(true));
  });

  it('do not change under a customer when the stock changes', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
    answers[STOCK] = [stock(EMPTY), stock(INSTANT_STOCK)];
    await openPage();
    await waitFor(() => expect(getRoute('Gamepass').checked).toBe(true));

    await act(() => vi.advanceTimersByTimeAsync(120_000));

    expect(requestsTo(STOCK)).toHaveLength(2);
    expect(getRoute('Gamepass').checked).toBe(true);
    screen.getByRole('radio', { name: 'Instant Transfer', description: new RegExp(km.robuxRoutes.available('24,512')) });
  });

  it.each([
    ['only one is on sale', { in_stock: true, routes: ['instant_transfer'], group_url: null }],
    ['the server is older than the page', { in_stock: true, group_url: null }],
  ])('are not offered as a choice when %s', async (_, robuxSend) => {
    answers[STOCK] = [ok(INSTANT_STOCK)];
    await openPage(robuxSend);

    expect(screen.queryByRole('radio', { name: 'Instant Transfer' })).toBeNull();
    screen.getByText(km.robux.inStock);
  });

  it('only offer what the owner sells', async () => {
    await openPage({ in_stock: false, routes: ['group_payout', 'gamepass'], group_url: null });

    expect(screen.queryByRole('radio', { name: 'Instant Transfer' })).toBeNull();
    expect(getRoute('Gamepass').checked).toBe(true);
  });

  it('keep the username, but ask again for another age', async () => {
    answers[STOCK] = [stock(INSTANT_STOCK)];
    await openPage();
    await user.click(getRoute('Gamepass'));
    await findAccount();
    await user.click(screen.getByRole('checkbox', { name: new RegExp(km.roblox.ageConfirm(16)) }));
    expect(getContinue().disabled).toBe(false);

    await user.click(getRoute('Instant Transfer'));

    expect(screen.getByLabelText('USERNAME ROBLOX').value).toBe('builder_kh');
    expect(screen.getByRole('checkbox', { name: new RegExp(km.roblox.ageConfirm(18)) }).getAttribute('aria-checked')).toBe('false');
    await user.click(getContinue());
    screen.getByText(km.roblox.ageRule(18));
    expect(requestsTo('GET /packages')).toHaveLength(0);
  });
});

describe('gamepass', () => {
  it('has only its own packages, and each one needs another price', async () => {
    await openGamepassPackage();

    expect(screen.getAllByRole('radio', { name: /Robux/ }).map((radio) => radio.value)).toEqual(['4', '5']);
    screen.getByText('143 Robux');
    screen.getByText(km.gamepass.why('100'));
    screen.getByText(km.gamepass.steps(143)[2]);

    await user.click(screen.getByRole('radio', { name: /^1700 Robux/ }));
    screen.getByText('2,429 Robux');
  });

  it('is needed before there is an order', async () => {
    await openGamepassPackage();

    await pay();

    expect(document.activeElement).toBe(getLink());
    expect(getLink().getAttribute('aria-invalid')).toBe('true');
    screen.getByText(km.gamepass.linkRule);
    await user.type(getLink(), 'https://www.roblox.com/games/123');
    await pay();
    screen.getByText(km.gamepass.linkRule);
    expect(requestsTo('POST /orders')).toHaveLength(0);
  });

  it('is sent by its number, and the order page says to keep it', async () => {
    await openGamepassPackage();
    await user.type(getLink(), 'https://www.roblox.com/game-pass/777/My-Robux');

    await pay();
    await screen.findByText(km.gamepass.keep('143'));

    expect(requestsTo('POST /orders')[0].body).toEqual({
      game: 'roblox',
      package_id: 4,
      player_id: 'Builder_KH',
      payment_method: 'bakong_khqr',
      age_verified: true,
      gamepass_id: '777',
    });
    screen.getByText('777 (143 Robux)');
  });

  it.each(['GAMEPASS_NOT_FOUND', 'GAMEPASS_NOT_OWNED', 'GAMEPASS_USED', 'GAMEPASS_NOT_FOR_SALE', 'GAMEPASS_WRONG_PRICE'])(
    'can be repaired after %s, and another one is another purchase',
    async (code) => {
      answers['POST /orders'] = [fail(422, code), fail(422, code), ok(ORDER, 201)];
      await openGamepassPackage();
      await user.type(getLink(), '777');

      await pay();
      await screen.findByText(km.errors[code]);
      await pay();
      await waitFor(() => expect(requestsTo('POST /orders')).toHaveLength(2));
      await user.clear(getLink());
      await user.type(getLink(), '778');
      await pay();
      await screen.findByText(km.gamepass.keep('143'));

      const [first, again, other] = requestsTo('POST /orders').map(({ idempotencyKey }) => idempotencyKey);
      expect(again).toBe(first);
      expect(other).not.toBe(first);
    },
  );

  it.each([
    ['paid', km.robuxRoutes.gamepass.sending, true],
    ['completed', km.robuxRoutes.gamepass.wait, false],
  ])('is explained while the order is %s', async (status, text, mustKeep) => {
    answers[POLL] = [ok({ data: { ...ORDER, status, paid_at: '2026-12-31T12:01:00Z' } })];
    await openGamepassPackage();
    await user.type(getLink(), '777');
    await pay();

    await screen.findByText((content) => content.includes(text));
    // Only Instant Transfer takes seconds.
    expect(screen.queryByText((content) => content.includes(km.robux.pending))).toBeNull();
    expect(Boolean(screen.queryByText(km.gamepass.keep('143')))).toBe(mustKeep);
  });
});

describe('group', () => {
  const openGroup = async () => {
    await openPage();
    await user.click(getRoute('Group Payout'));
    await findAccount();
  };

  it('is checked before anybody pays, and says which groups to join and when to come back', async () => {
    await openGroup();
    await screen.findByText(km.robuxGroup.notYet);

    expect(requestsTo(GROUPS).map(({ body }) => body)).toEqual([{ username: 'Builder_KH' }]);
    screen.getByText(km.robuxGroup.comeBack(14, '2027-01-14'));
    const link = screen.getByRole('link', { name: `${km.robuxGroup.open} Style Savvy` });
    expect(link.href).toBe('https://www.roblox.com/communities/34241253');
    await user.click(screen.getByRole('checkbox'));
    screen.getByRole('button', { name: km.packages.choose, description: km.robuxGroup.needed });
    expect(getContinue().disabled).toBe(true);
  });

  it('says when the wait of a member ends', async () => {
    answers[GROUPS] = [ok({ ...NEW_MEMBER, waiting: [{ name: 'Big Studio', eligible_at: '2027-01-05T20:00:00Z' }] })];
    await openGroup();

    await screen.findByText(km.robuxGroup.stillWaiting);
    // 20:00 UTC is already the next day in Cambodia.
    screen.getByText(km.robuxGroup.ready('Big Studio', '2027-01-06'));
    expect(getContinue().disabled).toBe(true);
  });

  it('lets a member buy as much as one of the groups can send', async () => {
    answers[GROUPS] = [ok(MEMBER)];
    await openGroup();
    await screen.findByText(km.robuxGroup.canReceive);
    await user.click(screen.getByRole('checkbox'));
    await user.click(getContinue());

    const small = await screen.findByRole('radio', { name: /^100 Robux/ });
    const large = screen.getByRole('radio', { name: /^1000 Robux/ });
    await waitFor(() => expect(large.disabled).toBe(true));
    expect(small.disabled).toBe(false);
    within(large.closest('label')).getByText(km.liveStock.out_of_stock);
    screen.getByText(km.robuxRoutes.group_payout.wait);
    expect(screen.queryByLabelText(km.gamepass.link)).toBeNull();
  });

  it('is not called refused when it could not be checked', async () => {
    answers[GROUPS] = [OFFLINE, ok(MEMBER)];
    await openGroup();
    await screen.findByText(km.errors.NETWORK_ERROR);
    expect(screen.queryByText(km.robuxGroup.notYet)).toBeNull();
    expect(getContinue().disabled).toBe(true);

    await click('button', km.common.tryAgain);

    await screen.findByText(km.robuxGroup.canReceive);
  });

  it('is not asked for the other routes', async () => {
    await openPage();
    await user.click(getRoute('Gamepass'));
    await findAccount();

    expect(requestsTo(GROUPS)).toHaveLength(0);
  });
});
