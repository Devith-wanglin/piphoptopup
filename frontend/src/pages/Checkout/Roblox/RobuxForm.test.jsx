import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import client from '../../../api/client';
import km from '../../../locales/km';
import { createFakeApi, fail, OFFLINE, ok } from '../../../testing/fakeApi';
import { stubModals } from '../../../testing/stubModals';
import CheckoutPage from '../CheckoutPage';

const ROBLOX = {
  slug: 'roblox',
  name: 'Roblox',
  input_type: 'username',
  region_notice: 'Gift card code in USD',
  delivery_types: ['api_direct', 'pin_stock'],
  robux_send: { in_stock: true, group_url: 'https://t.me/robux_stock' },
};
const ACCOUNT = {
  valid: true,
  user_id: 156,
  username: 'Builder_KH',
  display_name: 'Builder',
  has_verified_badge: false,
  avatar_url: 'https://tr.rbxcdn.com/avatar.png',
  created_at: '2021-06-15T08:30:00Z',
  account_age_days: 2018,
  account_age_years: 5,
};
const PRICE = { sell_price_usd: '1.20', sell_price_khr: 4800, badge_note: null };
const PACKAGES = [
  { id: 25, name: '$10 Gift Card', delivery_type: 'pin_stock', delivery_time: '1-5 seconds', ...PRICE },
  { id: 40, name: '100 Robux', sku: 'robux_viaid:100', delivery_type: 'api_direct', delivery_time: '5-60 seconds', ...PRICE },
];
const ORDER = {
  public_token: '3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11',
  order_number: 'TKH-20250101-0001',
  status: 'pending_payment',
  game: 'roblox',
  package_name: '100 Robux',
  delivery_type: 'api_direct',
  player_id: 'Builder_KH',
  zone_id: null,
  player_name: 'Builder',
  amount_usd: '1.20',
  amount_khr: 4800,
  payment: { method: 'bakong', qr_string: 'MOCK-KHQR', qr_image_url: null, expires_at: '2025-01-01T12:15:00Z' },
  created_at: '2025-01-01T12:00:00Z',
};
const LOOKUP = 'POST /roblox/lookup';
const STOCK = 'GET /stock/roblox';
const SOLD_OUT = { available_robux: 0, max_order_robux: 0, status: 'out_of_stock', updated_at: '2026-12-30T20:08:15Z', is_live: true };
const AGE = new RegExp(km.roblox.ageConfirm(18));
const GIFT_CARD_AGE = new RegExp(km.roblox.ageConfirm(16));
const ABOUT_ROBUX = `${km.robux.badge} ${km.robux.direct}`;
const ABOUT_EMPTY_STOCK = `${km.robux.badge} ${km.robux.outOfStock}`;
const ABOUT_GIFT_CARDS = `${km.roblox.giftCardBadge} ${km.roblox.giftCardText}`;

let answers;
let requests;
let user;

const requestsTo = (url) => requests.filter((request) => request.url === url);
const click = (role, name) => user.click(screen.getByRole(role, { name }));
const getField = () => screen.getByLabelText('USERNAME ROBLOX');
const getContinue = () => screen.getByRole('button', { name: km.packages.choose });
/** The found account. While a window is open, there is one in it and one on the page. */
const findAccount = (container = screen) => container.queryByRole('group', { name: km.robloxAccount.valid });

const openPage = async (changes) => {
  answers['GET /games'] = [ok({ games: [{ ...ROBLOX, ...changes }] })];
  render(<CheckoutPage />, { wrapper: MemoryRouter });
  await screen.findByRole('radio', { name: 'Roblox' });
};

const checkAccount = async (username = 'builder_kh') => {
  await user.type(getField(), username);
  await click('button', km.robloxAccount.check);
};

beforeEach(() => {
  vi.stubGlobal('scrollTo', vi.fn());
  // jsdom has no layout, and so no ResizeObserver. The checkbox of Radix needs one inside a form.
  vi.stubGlobal('ResizeObserver', class {
    observe() {}
    unobserve() {}
    disconnect() {}
  });
  stubModals();
  localStorage.clear();
  user = userEvent.setup();
  answers = {
    [LOOKUP]: [ok(ACCOUNT)],
    'GET /packages': [ok({ packages: PACKAGES })],
    'POST /orders': [ok(ORDER, 201)],
    [`GET /orders/t/${ORDER.public_token}`]: [ok({ data: ORDER })],
  };
  ({ adapter: client.defaults.adapter, requests } = createFakeApi(answers));
});

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('stock', () => {
  it('is announced in green', async () => {
    await openPage();

    screen.getByText(km.robux.inStock);
    screen.getByRole('radio', { name: 'Roblox', description: 'Robux' });
    expect(screen.queryByText(km.robux.outOfStock)).toBeNull();
    expect(screen.queryByRole('link', { name: km.robux.joinGroup })).toBeNull();
  });

  it('is announced as empty before the customer fills in anything, when the live number says so', async () => {
    answers[STOCK] = [ok(SOLD_OUT)];
    await openPage();

    await screen.findByRole('radio', { name: 'Robux Send', description: ABOUT_EMPTY_STOCK });
    expect(screen.queryByText(km.robux.inStock)).toBeNull();
    screen.getByRole('link', { name: km.robux.joinGroup });
    screen.getByRole('button', { name: km.packages.choose, description: km.robux.outOfStock });
    expect(requestsTo(STOCK)).toHaveLength(1);
  });

  it.each([
    ['is old', ok({ ...SOLD_OUT, is_live: false })],
    ['cannot be loaded', fail(500, 'SERVER_ERROR')],
  ])('stays open when the live number %s', async (_, answer) => {
    answers[STOCK] = [answer];
    await openPage();
    await waitFor(() => expect(requestsTo(STOCK)).toHaveLength(1));
    await act(async () => {});

    screen.getByText(km.robux.inStock);
    expect(screen.queryByText(km.robux.outOfStock)).toBeNull();
  });

  it('is not asked for while an admin has paused the sale', async () => {
    await openPage({ robux_send: { ...ROBLOX.robux_send, in_stock: false } });

    expect(requestsTo(STOCK)).toHaveLength(0);
  });

  it('sends customers to the gift cards while it is empty', async () => {
    await openPage({ robux_send: { ...ROBLOX.robux_send, in_stock: false } });

    expect(screen.getByRole('radio', { name: 'Robux Send', description: ABOUT_EMPTY_STOCK }).checked).toBe(false);
    expect(screen.getByRole('radio', { name: 'Roblox Gift Card', description: ABOUT_GIFT_CARDS }).checked).toBe(true);
    await user.type(screen.getByLabelText(km.roblox.username), 'Builder_KH');
    await click('checkbox', GIFT_CARD_AGE);
    await click('button', km.roblox.chooseCard);

    await user.click(await screen.findByRole('radio', { name: /កាត Roblox \$10/ }));
    screen.getByRole('button', { name: km.packages.pay });
  });

  it('leads to the group while it is empty, and nobody can go on', async () => {
    await openPage({ robux_send: { ...ROBLOX.robux_send, in_stock: false } });
    await click('radio', 'Robux Send');
    const link = screen.getByRole('link', { name: km.robux.joinGroup });

    expect(screen.queryByText(km.robux.inStock)).toBeNull();
    expect(link.getAttribute('href')).toBe('https://t.me/robux_stock');
    expect(link.getAttribute('target')).toBe('_blank');
    expect(link.getAttribute('rel')).toBe('noreferrer');

    // A customer can still check the account for later.
    await checkAccount();
    expect(findAccount()).not.toBeNull();
    expect(getContinue().disabled).toBe(true);
    screen.getByRole('button', { name: km.packages.choose, description: km.robux.outOfStock });
    await click('checkbox', AGE);
    await user.keyboard('{Enter}');
    expect(requestsTo('GET /packages')).toHaveLength(0);
  });

  it('is empty when no package of Roblox is on sale', async () => {
    await openPage({ delivery_types: [], robux_send: { ...ROBLOX.robux_send, in_stock: false } });

    expect(screen.getAllByText(km.robux.outOfStock).length).toBeGreaterThan(0);
    expect(screen.getAllByRole('radio')).toEqual([
      screen.getByRole('radio', { name: 'Roblox', description: km.games.direct }),
    ]);
    expect(screen.queryByRole('note')).toBeNull();
  });

  it('has no link without a group', async () => {
    await openPage({ robux_send: { in_stock: false, group_url: null } });
    await click('radio', 'Robux Send');

    expect(screen.getAllByText(km.robux.outOfStock).length).toBeGreaterThan(0);
    expect(screen.queryByRole('link', { name: km.robux.joinGroup })).toBeNull();
  });
});

describe('which accounts can get Robux', () => {
  it('is shown in four pictures', async () => {
    await openPage();
    const card = within(screen.getByRole('region', { name: km.robloxAccount.checkBeforeBuying }));

    card.getByText(km.robloxAccount.noRefund);
    // In the headline and in the rule. An order that failed is paid back (`km.support.refundPolicy`).
    expect(card.getAllByText(/បើផ្ញើជោគជ័យរួចហើយ/)).toHaveLength(2);
    expect(card.getAllByRole('listitem').slice(0, 4).map(({ textContent }) => textContent)).toEqual([
      `ROBLOX KIDS${km.robloxAccount.cannotBuy}`,
      `ROBLOX SELECT${km.robloxAccount.cannotBuy}`,
      `Unchecked${km.robloxAccount.cannotBuy}`,
      `ROBLOX${km.robloxAccount.canBuy}`,
    ]);
  });

  it('is explained to those who want to read more', async () => {
    await openPage();
    const details = screen.getByText(km.robloxAccount.readMore).closest('details');
    expect(details.open).toBe(false);

    await user.click(screen.getByText(km.robloxAccount.readMore));
    expect(details.open).toBe(true);
    expect(within(details).getAllByRole('listitem').map(({ textContent }) => textContent)).toEqual(km.robloxAccount.rules);
  });
});

describe('account', () => {
  it('has to be found before a customer can choose and pay', async () => {
    await openPage();
    expect(getContinue().disabled).toBe(true);
    screen.getByRole('button', { name: km.packages.choose, description: km.robloxAccount.checkFirst });

    await checkAccount('@builder_kh');
    expect(requestsTo(LOOKUP)[0].body).toEqual({ username: 'builder_kh' });
    const account = findAccount();
    // React moves the focus a moment after it shows the account.
    await waitFor(() => expect(document.activeElement).toBe(account));
    within(account).getByText('Builder');
    within(account).getByText('@Builder_KH');
    within(account).getByText('156');
    within(account).getByText('5 ឆ្នាំ');
    within(account).getByText(km.robloxAccount.kindUnknown);
    expect(account.querySelector('img').src).toBe(ACCOUNT.avatar_url);

    await user.click(getContinue());
    expect(screen.getByRole('alert').textContent).toBe(km.roblox.ageRule(18));
    expect(document.activeElement).toBe(screen.getByRole('checkbox', { name: AGE }));

    await click('checkbox', AGE);
    await user.click(getContinue());
    await user.click(await screen.findByRole('radio', { name: /100 Robux/ }));
    // The gift cards of the shop are another product.
    expect(screen.queryByRole('radio', { name: /កាត Roblox/ })).toBeNull();
    expect(within(screen.getByRole('note')).getAllByRole('listitem').map(({ textContent }) => textContent)).toEqual([
      km.robux.toAccount('Builder_KH'),
      km.robux.ageCheck,
      km.robux.twoStep,
      km.robux.check,
    ]);
    screen.getByRole('radio', { name: /5-60 វិនាទី/ });
    expect(document.querySelector('main img').src).toBe(ACCOUNT.avatar_url);

    await click('button', km.packages.pay);
    await screen.findByTitle(km.payment.qr);
    expect(requestsTo('POST /orders')[0].body).toEqual({
      game: 'roblox',
      package_id: 40,
      player_id: 'Builder_KH',
      payment_method: 'bakong_khqr',
      age_verified: true,
    });
  });

  it('needs 2-Step Verification for more than 500 Robux, which the pay button says too', async () => {
    const [, robux] = PACKAGES;
    answers['GET /packages'] = [
      ok({ packages: [500, 600].map((count) => ({ ...robux, id: count, name: `${count} Robux`, sku: `robux_viaid:${count}` })) }),
    ];
    await openPage();
    await checkAccount();
    await click('checkbox', AGE);
    await user.click(getContinue());

    await user.click(await screen.findByRole('radio', { name: /^500 Robux/ }));
    screen.getByRole('button', { name: km.packages.pay, description: '' });
    await click('radio', /^600 Robux/);
    screen.getByRole('button', { name: km.packages.pay, description: km.robux.twoStep });
  });

  it.each([
    ['an unknown name', fail(422, 'INVALID_PLAYER'), km.errors.INVALID_PLAYER],
    ['a banned account', fail(422, 'ACCOUNT_BANNED'), km.errors.ACCOUNT_BANNED],
    ['an account that the supplier refuses', fail(422, 'ACCOUNT_NOT_ELIGIBLE'), km.errors.ACCOUNT_NOT_ELIGIBLE],
    ['an outage', fail(503, 'LOOKUP_UNAVAILABLE'), km.errors.LOOKUP_UNAVAILABLE],
    ['too many tries', fail(429, 'RATE_LIMITED'), km.errors.RATE_LIMITED],
    ['a lost connection', OFFLINE, km.errors.NETWORK_ERROR],
  ])('explains %s, and the customer can try again', async (_, answer, message) => {
    answers[LOOKUP] = [answer, ok(ACCOUNT)];
    await openPage();
    await checkAccount();

    expect(screen.getByRole('alert').textContent).toBe(message);
    expect(findAccount()).toBeNull();
    expect(getContinue().disabled).toBe(true);
    expect(getField().value).toBe('builder_kh');

    await click('button', km.robloxAccount.check);
    expect(screen.queryByRole('alert')).toBeNull();
    expect(findAccount()).not.toBeNull();
    expect(getContinue().disabled).toBe(false);
  });

  it('is not looked for when the name is impossible', async () => {
    await openPage();
    await checkAccount('a_b_c');

    expect(screen.getByRole('alert').textContent).toBe(km.roblox.usernameRule);
    expect(document.activeElement).toBe(getField());
    expect(getField().getAttribute('aria-invalid')).toBe('true');
    expect(requestsTo(LOOKUP)).toHaveLength(0);

    await user.type(getField(), '1');
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('is asked for once, however often a customer presses', async () => {
    const { adapter } = client.defaults;
    let answer;
    client.defaults.adapter = async (config) => {
      if (config.url === '/roblox/lookup') {
        await new Promise((resolve) => {
          answer = resolve;
        });
      }

      return adapter(config);
    };
    await openPage();
    await user.type(getField(), 'builder_kh{Enter}{Enter}');

    expect(screen.getByRole('button', { name: km.robloxAccount.check }).disabled).toBe(true);
    screen.getByText(km.player.checking);
    await user.type(getField(), 'x');
    expect(getField().value).toBe('builder_kh');

    answer();
    await screen.findByText('@Builder_KH');
    expect(screen.queryByText(km.player.checking)).toBeNull();
    expect(requestsTo(LOOKUP)).toHaveLength(1);
  });

  it('is forgotten when the name changes', async () => {
    await openPage();
    await checkAccount();
    await user.type(getField(), '2');

    expect(findAccount()).toBeNull();
    expect(getContinue().disabled).toBe(true);
  });

  it('counts the first year in days', async () => {
    answers[LOOKUP] = [ok({ ...ACCOUNT, account_age_days: 12, account_age_years: 0 })];
    await openPage();
    await checkAccount();

    within(findAccount()).getByText('12 ថ្ងៃ');
  });

  it('has a simple icon when there is no picture, or when it does not load', async () => {
    answers[LOOKUP] = [ok({ ...ACCOUNT, avatar_url: null }), ok(ACCOUNT)];
    await openPage();
    await checkAccount();
    expect(findAccount().querySelector('img')).toBeNull();

    await click('button', km.robloxAccount.check);
    fireEvent.error(findAccount().querySelector('img'));
    expect(findAccount().querySelector('img')).toBeNull();
  });

  it('stays when a customer comes back from the packages', async () => {
    await openPage();
    await checkAccount();
    await click('checkbox', AGE);
    await user.click(getContinue());
    await user.click(await screen.findByRole('button', { name: km.packages.changePlayer }));

    await screen.findByText('@Builder_KH');
    expect(getField().value).toBe('Builder_KH');
    expect(getContinue().disabled).toBe(false);
    expect(document.activeElement).not.toBe(findAccount());
    expect(requestsTo(LOOKUP)).toHaveLength(1);
  });

  it('can be changed when the server refuses the order', async () => {
    answers['POST /orders'] = [fail(422, 'INVALID_PLAYER')];
    await openPage();
    await checkAccount();
    await click('checkbox', AGE);
    await user.click(getContinue());
    await user.click(await screen.findByRole('radio', { name: /100 Robux/ }));
    await click('button', km.packages.pay);
    expect((await screen.findByRole('alert')).textContent).toBe(km.errors.INVALID_PLAYER);

    await click('button', km.packages.changePlayer);
    expect((await screen.findByLabelText('USERNAME ROBLOX')).value).toBe('Builder_KH');
  });

  it('is checked again for the next order', async () => {
    answers['GET /games'] = [ok({ games: [ROBLOX] })];
    answers[`GET /orders/t/${ORDER.public_token}`] = [ok({ data: { ...ORDER, status: 'completed', payment: undefined } })];
    localStorage.setItem(
      'topupkh.active_order',
      JSON.stringify({ ...ORDER, gameName: 'Roblox', localExpiresAt: Date.now() + 60_000 }),
    );
    render(<CheckoutPage />, { wrapper: MemoryRouter });
    await user.click(await screen.findByRole('button', { name: km.newOrder.buyAgain }));
    await screen.findByText(km.robux.inStock);

    expect(getField().value).toBe('Builder_KH');
    expect(findAccount()).toBeNull();
    expect(getContinue().disabled).toBe(true);
  });
});

describe('windows', () => {
  it('check the account, which the page then uses', async () => {
    await openPage();
    await click('button', km.robloxAccount.checkMine);
    const dialog = screen.getByRole('dialog', { name: km.robloxAccount.checkMine });
    expect(within(dialog).getAllByRole('listitem').map(({ textContent }) => textContent)).toEqual(
      km.robloxAccount.settingsSteps.map((step, index) => `${index + 1}${step}`),
    );
    within(dialog).getByText(km.robloxAccount.limits);
    expect(within(dialog).queryByRole('button', { name: km.robloxAccount.use })).toBeNull();

    await user.type(within(dialog).getByLabelText(km.roblox.username), 'builder_kh{Enter}');
    await waitFor(() => expect(document.activeElement).toBe(findAccount(within(dialog))));
    within(findAccount(within(dialog))).getByText('5 ឆ្នាំ');

    await user.click(within(dialog).getByRole('button', { name: km.robloxAccount.use }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(findAccount()).not.toBeNull();
    expect(getContinue().disabled).toBe(false);
    expect(requestsTo(LOOKUP)).toHaveLength(1);
  });

  it.each([
    ['an example of a profile', km.robloxAccount.seeExample, km.robloxAccount.exampleTitle, km.robloxAccount.exampleSigns[0]],
    ['where the username is', km.robloxAccount.whereIsUsername, km.robloxAccount.whereIsUsername, km.robloxAccount.findSteps[0]],
  ])('show %s', async (_, button, title, text) => {
    await openPage();

    for (const closeButton of [km.common.understood, km.common.close]) {
      await click('button', button);
      const dialog = within(screen.getByRole('dialog', { name: title }));
      dialog.getByRole('img', { name: km.robloxAccount.drawing });
      dialog.getByText(text);

      await user.click(dialog.getByRole('button', { name: closeButton }));
      expect(screen.queryByRole('dialog')).toBeNull();
    }
  });
});

describe('gift cards', () => {
  it('are the other product of Roblox, and need no lookup', async () => {
    await openPage();
    expect(screen.getByRole('radio', { name: 'Robux Send', description: ABOUT_ROBUX }).checked).toBe(true);
    // Both products are always there, and each says how fast its Robux can be spent.
    screen.getByRole('radio', { name: 'Roblox Gift Card', description: ABOUT_GIFT_CARDS });

    await click('radio', 'Roblox Gift Card');
    expect(screen.queryByText(km.robux.inStock)).toBeNull();
    await user.type(screen.getByLabelText(km.roblox.username), 'Builder_KH');
    await click('checkbox', GIFT_CARD_AGE);
    await click('button', km.roblox.chooseCard);

    await screen.findByRole('radio', { name: /កាត Roblox \$10/ });
    expect(screen.queryByRole('radio', { name: /100 Robux/ })).toBeNull();
    expect(screen.queryByRole('note')).toBeNull();
    expect(requestsTo(LOOKUP)).toHaveLength(0);

    await click('button', km.packages.changePlayer);
    expect((await screen.findByRole('radio', { name: 'Roblox Gift Card' })).checked).toBe(true);
    expect(screen.getByLabelText(km.roblox.username).value).toBe('Builder_KH');

    // The name was for the gift card and was never checked.
    await click('radio', 'Robux Send');
    expect(getField().value).toBe('');
  });

  it('are not mentioned when the shop has none', async () => {
    await openPage({ delivery_types: ['api_direct'] });

    screen.getByText(km.robux.inStock);
    screen.getByText(km.roblox.passwordHint);
    expect(screen.getAllByRole('radio')).toHaveLength(1);
    expect(screen.queryByRole('note')).toBeNull();
    expect(screen.queryByText(new RegExp(km.roblox.codeHint))).toBeNull();
  });
});
