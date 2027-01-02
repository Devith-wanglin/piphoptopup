import { screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const PACKAGE = {
  id: 3,
  game_id: 1,
  name: '56 Diamonds',
  primary_sku: 'MLBB-DIA-56',
  backup_sku: null,
  delivery_type: 'api_direct',
  cost_price: '0.80',
  sell_price_usd: '0.99',
  sell_price_khr: 4000,
  badge_note: null,
  is_active: true,
};
const HIDDEN = { ...PACKAGE, id: 10, name: 'Twilight Pass', sell_price_usd: '0.75', badge_note: '1x per account', is_active: false };
const LIST = ok({ data: [PACKAGE, HIDDEN], game: { id: 1, slug: 'mlbb', name: 'Mobile Legends: Bang Bang' } });

const NO_GAMECORE = ok({ data: { is_enabled: true, products: [] } });

const openPackages = async (answers) => {
  const page = openAdmin('/admin/packages', { 'GET /packages': [LIST], ...answers });
  await screen.findByRole('table', { name: kmAdmin.nav.packages });

  return page;
};

const retype = async (user, label, text) => {
  await user.clear(screen.getByLabelText(label));
  await user.type(screen.getByLabelText(label), text);
};

describe('packages', () => {
  it('lists active and inactive packages with their profit', async () => {
    const { requestsTo } = await openPackages();
    const [, active, inactive] = screen.getAllByRole('row');

    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'mlbb' });
    within(active).getByText('$0.80');
    within(active).getByText('$0.99 / 4,000៛');
    within(active).getByText('$0.19 (19.2%)');
    within(active).getByText(kmAdmin.packages.active);
    within(inactive).getByText('1x per account');
    within(inactive).getByText('-$0.05 (-6.7%) ខាត');
    within(inactive).getByText(kmAdmin.packages.inactive);
  });

  it('edits a package and sends only the changes', async () => {
    const { user, requestsTo } = await openPackages({
      'PATCH /packages/3': [ok({ data: { ...PACKAGE, sell_price_usd: '1.29' } })],
    });
    await user.click(screen.getByRole('button', { name: 'កែ 56 Diamonds' }));
    const dialog = screen.getByRole('dialog', { name: 'កែ 56 Diamonds' });
    expect(screen.getByLabelText(kmAdmin.packages.costUsd).value).toBe('0.80');

    await retype(user, kmAdmin.packages.priceUsd, '1.29');
    within(dialog).getByText(/\$0\.49 \(38\.0%\)/);
    await user.click(screen.getByLabelText(kmAdmin.packages.isActive));
    await user.click(screen.getByRole('button', { name: kmAdmin.common.save }));

    await screen.findByText('បានរក្សាទុក 56 Diamonds។');
    await screen.findByRole('table');
    expect(requestsTo('PATCH /packages/3')[0].body).toEqual({ sell_price_usd: '1.29', is_active: false });
    expect(requestsTo('GET /packages')).toHaveLength(2);
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('shows the validation errors of the server and keeps the input', async () => {
    const { user } = await openPackages({
      'PATCH /packages/3': [
        fail(400, 'VALIDATION_FAILED', { details: { sell_price_usd: ['The price must be at least 0.01.'] } }),
        OFFLINE,
      ],
    });
    await user.click(screen.getByRole('button', { name: 'កែ 56 Diamonds' }));
    await retype(user, kmAdmin.packages.priceUsd, '0');
    await user.click(screen.getByRole('button', { name: kmAdmin.common.save }));

    await screen.findByText(kmAdmin.packages.rules.sell_price_usd);
    expect(screen.getByLabelText(kmAdmin.packages.priceUsd).getAttribute('aria-invalid')).toBe('true');
    expect(screen.getByLabelText(kmAdmin.packages.costUsd).getAttribute('aria-invalid')).toBe('false');
    expect(screen.getByLabelText(kmAdmin.packages.priceUsd).value).toBe('0');
    expect(screen.queryByText('The price must be at least 0.01.')).toBeNull();

    await user.click(screen.getByRole('button', { name: kmAdmin.common.save }));
    await screen.findByText(km.errors.NETWORK_ERROR);
    expect(screen.queryByText(kmAdmin.packages.rules.sell_price_usd)).toBeNull();
  });

  it('creates a package', async () => {
    const { user, requestsTo } = await openPackages({
      'POST /packages': [ok({ data: { ...PACKAGE, id: 11, name: '514 Diamonds' } }, 201)],
    });
    await user.click(screen.getByRole('button', { name: kmAdmin.packages.create }));
    screen.getByRole('dialog', { name: 'កញ្ចប់ថ្មីសម្រាប់ Mobile Legends' });
    await user.type(screen.getByLabelText(kmAdmin.packages.name), '514 Diamonds');
    await user.type(screen.getByLabelText(kmAdmin.packages.costUsd), '7');
    await user.type(screen.getByLabelText(kmAdmin.packages.priceUsd), '8.50');
    await user.type(screen.getByLabelText('Primary SKU'), 'MLBB-DIA-514');
    await user.click(screen.getByRole('button', { name: kmAdmin.common.save }));

    await screen.findByText(kmAdmin.packages.saved('514 Diamonds'));
    expect(requestsTo('POST /packages')[0].body).toEqual({
      game_id: 1,
      name: '514 Diamonds',
      primary_sku: 'MLBB-DIA-514',
      backup_sku: '',
      cost_price: '7',
      sell_price_usd: '8.50',
      badge_note: '',
      is_active: true,
    });
  });

  it('switches to the packages of another game', async () => {
    const pkg = { ...PACKAGE, id: 12, game_id: 2, name: '100 Diamonds', primary_sku: 'FF-DIA-100' };
    const { user, requestsTo } = await openPackages({
      'GET /packages': [LIST, ok({ data: [pkg], game: { id: 2, slug: 'freefire', name: 'Garena Free Fire' } })],
      'POST /packages': [ok({ data: { ...pkg, id: 24, name: '50 Diamonds' } }, 201)],
    });
    await user.click(screen.getByRole('radio', { name: 'Free Fire' }));
    await screen.findByText('FF-DIA-100');
    expect(requestsTo('GET /packages')[1].params).toEqual({ game: 'freefire' });
    expect(screen.queryByText('MLBB-DIA-56')).toBeNull();

    await user.click(screen.getByRole('button', { name: kmAdmin.packages.create }));
    screen.getByRole('dialog', { name: kmAdmin.packages.createFor('Free Fire') });
    await user.type(screen.getByLabelText(kmAdmin.packages.name), '50 Diamonds');
    await user.click(screen.getByRole('button', { name: kmAdmin.common.save }));

    await screen.findByText(kmAdmin.packages.saved('50 Diamonds'));
    expect(requestsTo('POST /packages')[0].body.game_id).toBe(2);
    expect(requestsTo('GET /packages')[2].params).toEqual({ game: 'freefire' });
  });

  describe('routes of Robux', () => {
    const ROBUX = { ...PACKAGE, id: 40, game_id: 3, name: '100 Robux', primary_sku: 'robux_viaid:100' };
    const GAMEPASS = { ...ROBUX, id: 41, name: '100 Robux (Gamepass)', primary_sku: 'robux_gamepass:100' };
    const HIDDEN_GAMEPASS = { ...GAMEPASS, id: 42, name: '500 Robux (Gamepass)', primary_sku: 'robux_gamepass:500', is_active: false };
    const GIFT_CARD = { ...ROBUX, id: 25, name: '$10 Gift Card', primary_sku: 'RBX-PIN-10', delivery_type: 'pin_stock' };
    const list = (pausedRoutes, packages = [GIFT_CARD, ROBUX, GAMEPASS, HIDDEN_GAMEPASS]) =>
      ok({ data: packages, game: { id: 3, slug: 'roblox', name: 'Roblox', robux_paused: false, paused_routes: pausedRoutes } });
    const route = (name, changes) => ({
      route: 'gamepass',
      name,
      is_paused: false,
      min_robux: 25,
      packages: { total: 2, active: 1 },
      status: 'IN_STOCK',
      reason: 'shared_pool',
      quantity: null,
      max_per_order: 14206,
      cost_usd: '8.5700',
      observed_at: '2026-12-31T05:00:00Z',
      is_stale: false,
      low_stock: 5000,
      ...changes,
    });
    const INSTANT = route('Instant Transfer', { route: 'instant_transfer', min_robux: 10, status: 'OUT_OF_STOCK', quantity: 0, max_per_order: 0, cost_usd: null });
    const routes = (...gamepass) => ok({ data: [INSTANT, ...gamepass] });
    const TEXTS = kmAdmin.robux;
    const NO_PACKAGE = { is_paused: true, packages: { total: 0, active: 0 } };

    const openRoblox = async (answers) => {
      const page = openAdmin('/admin/packages?game=roblox', { 'GET /packages': [list([])], 'GET /roblox/routes': [routes(route('Gamepass'))], 'GET /roblox/gamecore': [NO_GAMECORE], ...answers });
      await screen.findByRole('heading', { name: 'Instant Transfer' }, { timeout: 3000 }).catch(() => {});

      return page;
    };
    const card = (name) => within(screen.getByRole('heading', { name: new RegExp(`^${name}`) }).closest('li'));
    /** The status of every package in the table. */
    const getStatuses = () => screen.getAllByRole('row').slice(1).map((row) => within(row).getAllByRole('cell')[5].textContent);

    it('are listed with their stock, their cost and their packages', async () => {
      await openRoblox();

      card('Instant Transfer').getByText('0 Robux');
      card('Instant Transfer').getByText(kmAdmin.stock.statuses.OUT_OF_STOCK);
      card('Gamepass').getByText(kmAdmin.stock.maxPerOrder('14,206 Robux'));
      card('Gamepass').getByText(
        [kmAdmin.stock.poolCost('$8.57'), TEXTS.minimum('25 Robux'), TEXTS.packages(1, 2)].join(' · '),
      );
    });

    it('stop and start alone', async () => {
      const { user, requestsTo } = await openRoblox({
        'GET /packages': [list([]), list(['gamepass']), list([])],
        'GET /roblox/routes': [routes(route('Gamepass')), routes(route('Gamepass', { is_paused: true })), routes(route('Gamepass'))],
        'PATCH /roblox/routes/gamepass': [ok({ data: [] })],
      });
      const { active, inactive, paused } = kmAdmin.packages;
      await screen.findByRole('table', { name: kmAdmin.nav.packages });
      expect(getStatuses()).toEqual([active, active, active, inactive]);

      await user.click(screen.getByRole('button', { name: `${TEXTS.stop} Gamepass` }));
      await screen.findByText(TEXTS.stopped('Gamepass'));
      await waitFor(() => expect(getStatuses()).toEqual([active, active, paused, inactive]));

      await user.click(await screen.findByRole('button', { name: `${TEXTS.start} Gamepass` }));
      await screen.findByText(TEXTS.started('Gamepass'));
      await waitFor(() => expect(getStatuses()).toEqual([active, active, active, inactive]));
      expect(requestsTo('PATCH /roblox/routes/gamepass').map(({ body }) => body)).toEqual([{ is_paused: true }, { is_paused: false }]);
    });

    it('get their packages with the first prices, and nothing to start before that', async () => {
      const { user, requestsTo } = await openRoblox({
        'GET /packages': [list(['gamepass'], []), list(['gamepass'], [GAMEPASS])],
        'GET /roblox/routes': [routes(route('Gamepass', NO_PACKAGE)), routes(route('Gamepass', { is_paused: true }))],
        'POST /roblox/routes/gamepass/prices': [ok({ data: { created: 8, updated: 0, without_price: [5000, 20000], routes: [] } })],
      });
      card('Gamepass').getByText(TEXTS.noPackage);
      expect(screen.queryByRole('button', { name: `${TEXTS.start} Gamepass` })).toBeNull();

      await user.click(screen.getByRole('button', { name: `${TEXTS.setPrices} Gamepass` }));
      await retype(user, TEXTS.markup, '12.5');
      await user.click(screen.getByRole('button', { name: TEXTS.apply }));

      await screen.findByText(`Gamepass: ${TEXTS.priced(8, 0)} ${TEXTS.withoutPrice('5,000, 20,000')}`);
      expect(requestsTo('POST /roblox/routes/gamepass/prices')[0].body).toEqual({ markup_percent: '12.5' });
      await screen.findByRole('button', { name: `${TEXTS.start} Gamepass` });
      expect(screen.queryByLabelText(TEXTS.markup)).toBeNull();
      await screen.findByRole('table', { name: kmAdmin.nav.packages });
    });

    it('keep the input after an error, and explain it', async () => {
      const { user } = await openRoblox({
        'POST /roblox/routes/gamepass/prices': [fail(400, 'VALIDATION_FAILED', { details: { markup_percent: ['x'] } }), fail(503, 'SUPPLIER_CHECK_UNAVAILABLE')],
      });
      await user.click(screen.getByRole('button', { name: `${TEXTS.setPrices} Gamepass` }));
      await retype(user, TEXTS.markup, '500');
      await user.click(screen.getByRole('button', { name: TEXTS.apply }));
      await screen.findByText(TEXTS.markupRule);
      expect(screen.getByLabelText(TEXTS.markup).value).toBe('500');

      await user.click(screen.getByRole('button', { name: TEXTS.apply }));
      expect((await screen.findByRole('alert')).textContent).toBe(km.errors.SUPPLIER_CHECK_UNAVAILABLE);
      expect(screen.queryByText(TEXTS.markupRule)).toBeNull();
    });

    it('say that a start switches all packages on, and explain a lost connection', async () => {
      const { user } = await openRoblox({
        'GET /roblox/routes': [routes(route('Gamepass', { packages: { total: 2, active: 0 } }))],
        'PATCH /roblox/routes/gamepass': [OFFLINE],
      });
      card('Gamepass').getByText(TEXTS.allInactive);

      await user.click(screen.getByRole('button', { name: `${TEXTS.start} Gamepass` }));

      expect((await screen.findByRole('alert')).textContent).toBe(km.errors.NETWORK_ERROR);
      expect(screen.getByRole('button', { name: `${TEXTS.start} Gamepass` }).disabled).toBe(false);
    });

    it('ask LimbLox when the admin wants it, and the menu gets the new number too', async () => {
      const stock = (robux, status) =>
        ok({ available_robux: robux, max_order_robux: robux, status, updated_at: '2026-12-30T20:08:15Z', is_live: true });
      const run = (status) => ok({ data: [1, 2, 3].map((id) => ({ id, status, error_category: null, products_changed: 1 })) });
      const { user, requestsTo } = await openRoblox({
        'GET /roblox/routes': [routes(route('Gamepass')), routes(route('Gamepass', { max_per_order: 20000 }))],
        'GET /stock/roblox': [stock(0, 'out_of_stock'), stock(24512, 'in_stock')],
        'POST /suppliers/limblox/refresh': [run('queued')],
        'GET /suppliers/limblox/runs': [run('succeeded')],
      });

      await user.click(screen.getByRole('button', { name: `${kmAdmin.stock.checkNow} LimbLox` }));

      await screen.findByText(kmAdmin.stock.result(3, 3));
      await card('Gamepass').findByText(kmAdmin.stock.maxPerOrder('20,000 Robux'));
      expect(await screen.findAllByText('24,512 Robux')).toHaveLength(2);
      expect(requestsTo('POST /suppliers/limblox/refresh')).toHaveLength(1);
    });

    it('do not hide the packages when they cannot be loaded', async () => {
      await openRoblox({ 'GET /roblox/routes': [fail(404, 'NOT_FOUND')] });

      await screen.findByRole('table', { name: kmAdmin.nav.packages });
      await screen.findByRole('button', { name: km.common.tryAgain });
    });

    it('are only for Roblox', async () => {
      await openPackages();

      expect(screen.queryByText(TEXTS.title)).toBeNull();
      expect(screen.queryByRole('button', { name: `${kmAdmin.stock.checkNow} LimbLox` })).toBeNull();
    });
  });

  describe('products of Nexus', () => {
    const TEXTS = kmAdmin.gameCore;
    const ROBLOX = ok({ data: [], game: { id: 3, slug: 'roblox', name: 'Roblox', robux_paused: false, paused_routes: [] } });
    const product = (changes) => ({
      id: 7,
      product_id: 'roblox:robux-code:2000',
      name: '2000 Robux',
      kind: 'card',
      amount: '2000 ROBUX',
      regions: ['US'],
      problem: null,
      cost_usd: '20.4800',
      status: 'IN_STOCK',
      observed_at: '2026-12-31T05:00:00Z',
      is_stale: false,
      is_started: false,
      packages: [],
      has_package: false,
      ...changes,
    });
    const PKG = { id: 50, name: '2000 Robux Gift Card', primary_sku: 'RBX-PIN-2000 Robux', is_active: true, sell_price_usd: '22.53' };
    const TOP_UP = product({ id: 8, product_id: 'roblox:robux-username:80', amount: '80 ROBUX', name: '80 Robux', kind: 'top_up', regions: ['global'], cost_usd: '0.6700' });
    const UNUSABLE = product({ id: 9, product_id: 'roblox:robux-username:600', name: '600 Robux', amount: '600 ROBUX', kind: null, problem: 'fields' });
    const list = (products, extra) => ok({ data: { is_enabled: true, products, ...extra } });

    const openGameCore = async (answers) => {
      const page = openAdmin('/admin/packages?game=roblox', { 'GET /packages': [ROBLOX], 'GET /roblox/routes': [ok({ data: [] })], ...answers });
      await screen.findByRole('heading', { name: TEXTS.title });

      return page;
    };
    const item = (name) => within(screen.getByRole('listitem', { name: new RegExp(`^${name} `) }));

    it('are loaded, linked, priced and started', async () => {
      const linked = product({ packages: [PKG] });
      const { user, requestsTo } = await openGameCore({
        'GET /roblox/gamecore': [list([])],
        'POST /roblox/gamecore/sync': [list([product(), TOP_UP, UNUSABLE])],
        'POST /roblox/gamecore/products/7/link': [list([linked, TOP_UP, UNUSABLE])],
        'POST /roblox/gamecore/prices': [
          fail(400, 'VALIDATION_FAILED', { details: { markup_percent: ['x'] } }),
          list([product({ packages: [{ ...PKG, sell_price_usd: '21.51' }] })], { updated: 1 }),
        ],
        'PATCH /roblox/gamecore/products/7': [list([product({ packages: [PKG], is_started: true })])],
      });
      await screen.findByText(TEXTS.empty);

      await user.click(screen.getByRole('button', { name: TEXTS.load }));
      await screen.findByText(TEXTS.loaded(3));
      // There is no Instant Transfer of 80 Robux that it could step in for.
      item('80 Robux').getByText(TEXTS.noInstant);
      expect(item('80 Robux').queryByRole('button')).toBeNull();
      screen.getByText(`600 Robux: ${TEXTS.problems.fields}`);

      // The ID shows which of two products with the same name it is.
      await user.click(screen.getByRole('button', { name: `${TEXTS.link} 2000 Robux (${TEXTS.kinds.card}, roblox:robux-code:2000)` }));
      await screen.findByText(TEXTS.linked('2000 Robux'));
      item('2000 Robux').getByText(/\$2\.05 \(9\.1%\)/);
      item('2000 Robux').getByText(kmAdmin.robux.paused);

      const markup = screen.getByLabelText(kmAdmin.robux.markup);
      await user.clear(markup);
      await user.type(markup, '500');
      await user.click(screen.getByRole('button', { name: TEXTS.prices }));
      await screen.findByText(kmAdmin.robux.markupRule);
      await user.clear(markup);
      await user.type(markup, '5');
      await user.click(screen.getByRole('button', { name: TEXTS.prices }));
      await screen.findByText(TEXTS.priced(1));
      expect(requestsTo('POST /roblox/gamecore/prices')[1].body).toEqual({ kind: 'card', markup_percent: '5' });

      await user.click(item('2000 Robux').getByRole('button', { name: new RegExp(`^${kmAdmin.robux.start}`) }));
      await screen.findByText(kmAdmin.robux.started('2000 Robux'));
      item('2000 Robux').getByText(kmAdmin.robux.onSale);
      expect(requestsTo('PATCH /roblox/gamecore/products/7')[0].body).toEqual({ is_paused: false });
      // The table below has the new prices and packages too.
      expect(requestsTo('GET /packages').length).toBeGreaterThan(4);
    });

    it('warn before the owner loses money, and when nothing is sold', async () => {
      const { user } = await openGameCore({
        'GET /roblox/gamecore': [list([product({ is_started: true, is_stale: true, packages: [{ ...PKG, sell_price_usd: '20.00' }] })])],
        'PATCH /roblox/gamecore/products/7': [OFFLINE],
      });

      await screen.findByText(TEXTS.loss);
      screen.getByText(TEXTS.stale);
      await user.click(item('2000 Robux').getByRole('button', { name: new RegExp(`^${kmAdmin.robux.stop}`) }));
      await item('2000 Robux').findByText(km.errors.NETWORK_ERROR);
      item('2000 Robux').getByText(kmAdmin.robux.onSale);
    });

    it('say when Nexus is switched off', async () => {
      await openGameCore({ 'GET /roblox/gamecore': [ok({ data: { is_enabled: false, products: [] } })] });

      await screen.findByText(TEXTS.disabled);
      expect(screen.queryByRole('button', { name: TEXTS.load })).toBeNull();
    });
  });

  it('opens the game of the address', async () => {
    const { requestsTo } = openAdmin('/admin/packages?game=freefire', { 'GET /packages': [LIST] });
    await screen.findByRole('table', { name: kmAdmin.nav.packages });

    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'freefire' });
    expect(screen.getByRole('radio', { name: 'Free Fire' }).getAttribute('aria-checked')).toBe('true');
  });
});
