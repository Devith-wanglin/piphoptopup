import { screen, within } from '@testing-library/react';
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

  describe('sale of Robux', () => {
    const ROBUX = { ...PACKAGE, id: 40, game_id: 3, name: '100 Robux', primary_sku: 'robux_viaid:100' };
    const HIDDEN_ROBUX = { ...ROBUX, id: 41, name: '500 Robux', primary_sku: 'robux_viaid:500', is_active: false };
    const GIFT_CARD = { ...ROBUX, id: 25, name: '$10 Gift Card', primary_sku: 'RBX-PIN-10', delivery_type: 'pin_stock' };
    const list = (isPaused, packages = [ROBUX]) =>
      ok({ data: packages, game: { id: 3, slug: 'roblox', name: 'Roblox', robux_paused: isPaused } });

    const openRoblox = async (answers) => {
      const page = openAdmin('/admin/packages?game=roblox', answers);
      await screen.findByText('Robux Send');

      return page;
    };

    /** The status of every package in the table. */
    const getStatuses = () => screen.getAllByRole('row').slice(1).map((row) => within(row).getAllByRole('cell')[5].textContent);

    it('stops and starts again', async () => {
      const { user, requestsTo } = await openRoblox({
        'GET /packages': [false, true, false].map((isPaused) => list(isPaused, [GIFT_CARD, ROBUX, HIDDEN_ROBUX])),
        'PATCH /roblox/robux': [ok({ data: { robux_paused: true } }), ok({ data: { robux_paused: false } })],
      });
      const { active, inactive, paused } = kmAdmin.packages;
      screen.getByText(kmAdmin.robux.onSale);
      expect(getStatuses()).toEqual([active, active, inactive]);

      await user.click(screen.getByRole('button', { name: kmAdmin.robux.stop }));
      await screen.findByText(kmAdmin.robux.stopped);
      await screen.findByText(kmAdmin.robux.paused);
      expect(getStatuses()).toEqual([active, paused, inactive]);

      await user.click(screen.getByRole('button', { name: kmAdmin.robux.start }));
      await screen.findByText(kmAdmin.robux.started);
      await screen.findByText(kmAdmin.robux.onSale);
      expect(getStatuses()).toEqual([active, active, inactive]);
      expect(requestsTo('PATCH /roblox/robux').map(({ body }) => body)).toEqual([
        { robux_paused: true },
        { robux_paused: false },
      ]);
    });

    it('explains an error and can be tried again', async () => {
      const { user } = await openRoblox({ 'GET /packages': [list(false)], 'PATCH /roblox/robux': [OFFLINE] });
      await user.click(screen.getByRole('button', { name: kmAdmin.robux.stop }));

      expect((await screen.findByRole('alert')).textContent).toBe(km.errors.NETWORK_ERROR);
      expect(screen.getByRole('button', { name: kmAdmin.robux.stop }).disabled).toBe(false);
      screen.getByText(kmAdmin.robux.onSale);
    });

    it.each([
      ['which nobody has paused', false],
      ['which is paused as well', true],
    ])('starts when every package is inactive, %s', async (_, isPaused) => {
      const { user, requestsTo } = await openRoblox({
        'GET /packages': [list(isPaused, [GIFT_CARD, HIDDEN_ROBUX]), list(false)],
        'PATCH /roblox/robux': [ok({ data: { robux_paused: false } })],
      });
      screen.getByText(kmAdmin.robux.allInactive);
      expect(screen.queryByRole('button', { name: kmAdmin.robux.stop })).toBeNull();

      await user.click(screen.getByRole('button', { name: kmAdmin.robux.start }));
      await screen.findByText(kmAdmin.robux.onSale);
      expect(requestsTo('PATCH /roblox/robux').map(({ body }) => body)).toEqual([{ robux_paused: false }]);
    });

    it.each([
      ['no package', []],
      ['only gift cards', [GIFT_CARD]],
    ])('has nothing to start with %s', async (_, packages) => {
      await openRoblox({ 'GET /packages': [list(false, packages)] });

      screen.getByText(kmAdmin.robux.noPackage);
      expect(screen.queryByRole('button', { name: kmAdmin.robux.stop })).toBeNull();
      expect(screen.queryByRole('button', { name: kmAdmin.robux.start })).toBeNull();
    });

    it('is only for Roblox', async () => {
      await openPackages();

      expect(screen.queryByText('Robux Send')).toBeNull();
    });
  });

  it('shows the stock of LimbLox above the packages of Roblox, and asks LimbLox when the admin wants it', async () => {
    const stock = (robux, status) =>
      ok({ available_robux: robux, max_order_robux: robux, status, updated_at: '2026-12-30T20:08:15Z', is_live: true });
    const run = (status) => ok({ data: [{ id: 1, status, error_category: null, products_changed: 1 }] });
    const { user, requestsTo } = openAdmin('/admin/packages?game=roblox', {
      'GET /packages': [ok({ data: [], game: { id: 3, slug: 'roblox', name: 'Roblox', robux_paused: false } })],
      'GET /stock/roblox': [stock(0, 'out_of_stock'), stock(24512, 'in_stock')],
      'POST /suppliers/limblox/refresh': [run('queued')],
      'GET /suppliers/limblox/runs': [run('succeeded')],
    });
    const button = await screen.findByRole('button', { name: `${kmAdmin.stock.checkNow} LimbLox` });
    const card = within(button.closest('section'));
    await card.findByText('0 Robux');
    card.getByText(km.liveStock.out_of_stock);
    card.getByText(kmAdmin.stock.clock('03:08'));

    await user.click(button);
    await card.findByText('24,512 Robux');
    card.getByText(km.liveStock.in_stock);
    card.getByText(kmAdmin.stock.result(1, 1));
    expect(requestsTo('POST /suppliers/limblox/refresh')).toHaveLength(1);
  });

  it('shows no stock of LimbLox above the packages of another game', async () => {
    await openPackages();

    expect(screen.queryByRole('button', { name: `${kmAdmin.stock.checkNow} LimbLox` })).toBeNull();
  });

  it('opens the game of the address', async () => {
    const { requestsTo } = openAdmin('/admin/packages?game=freefire', { 'GET /packages': [LIST] });
    await screen.findByRole('table', { name: kmAdmin.nav.packages });

    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'freefire' });
    expect(screen.getByRole('radio', { name: 'Free Fire' }).getAttribute('aria-checked')).toBe('true');
  });
});
