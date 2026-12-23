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

  it('opens the game of the address', async () => {
    const { requestsTo } = openAdmin('/admin/packages?game=freefire', { 'GET /packages': [LIST] });
    await screen.findByRole('table', { name: kmAdmin.nav.packages });

    expect(requestsTo('GET /packages')[0].params).toEqual({ game: 'freefire' });
    expect(screen.getByRole('radio', { name: 'Free Fire' }).getAttribute('aria-checked')).toBe('true');
  });
});
