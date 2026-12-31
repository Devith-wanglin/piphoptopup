import { cleanup, screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const TEXTS = kmAdmin.suppliers;

const supplier = (code, name, unverified, verified) => ({
  code,
  name,
  capabilities: [
    { name: 'stock_quantity', status: code === 'topix' ? 'not_supported' : 'verified', evidence: `Evidence of ${name}` },
  ],
  mappings: [
    { state: 'unverified', total: unverified },
    { state: 'verified', total: verified },
    { state: 'disabled', total: 0 },
  ],
});
const SUPPLIERS = ok({ data: [supplier('topix', 'Topix', 2, 0), supplier('limblox', 'LimbLox', 1, 0)] });

const LIMBLOX = {
  id: 5,
  supplier: 'limblox',
  package: { id: 40, name: '100 Robux', game: 'roblox', primary_sku: 'robux_viaid:100', delivery_type: 'api_direct', is_active: true },
  product_code: 'instant_transfer',
  is_shared_pool: true,
  pool_units: 100,
  state: 'unverified',
  has_duplicate: false,
  region: null,
  note: null,
  verified_by: null,
  verified_at: null,
};
const TOPIX = {
  ...LIMBLOX,
  id: 6,
  supplier: 'topix',
  package: { ...LIMBLOX.package, id: 41, name: '86 Diamonds', game: 'mlbb', primary_sku: 'mlbb:86', is_active: false },
  product_code: 'mlbb:86',
  is_shared_pool: false,
  pool_units: null,
  state: 'verified',
  has_duplicate: true,
  verified_by: 'Admin',
  verified_at: '2026-12-28T12:00:00Z',
};
const list = (rows, meta = {}) =>
  ok({ data: rows, meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1, ...meta } });

const open = async (answers, path = '/admin/suppliers') => {
  const page = openAdmin(path, { 'GET /suppliers': [SUPPLIERS], 'GET /inventory/mappings': [list([LIMBLOX, TOPIX])], ...answers });
  await screen.findByRole('table', { name: TEXTS.mappings });

  return page;
};

const openCheck = (user) => user.click(screen.getByRole('button', { name: `${TEXTS.check} 100 Robux LimbLox` }));

describe('suppliers', () => {
  it('shows what each supplier can tell us', async () => {
    await open();
    const card = (await screen.findByRole('heading', { name: 'Topix' })).closest('section');

    expect(within(card).getByText(TEXTS.states.unverified).nextSibling.textContent).toBe('2');
    within(card).getByText(TEXTS.capability.stock_quantity);
    within(card).getByText(TEXTS.evidence.not_supported);
    within(card).getByText('Evidence of Topix');
  });

  describe('balance', () => {
    const { balance: BALANCE } = kmAdmin;
    const withBalance = (changes) =>
      ok({
        data: [
          { ...supplier('topix', 'Topix', 2, 0), balance: { balance_usd: '5.47', checked_at: '2026-12-31T05:00:00Z', low_balance_usd: '5.00', is_low: false } },
          { ...supplier('limblox', 'LimbLox', 1, 0), balance: { balance_usd: null, checked_at: null, low_balance_usd: '5.00', is_low: false, ...changes } },
        ],
      });
    const card = (name) => within(screen.getByRole('heading', { name }).closest('section'));

    it('is shown with the time of the check, also when it is low or unknown', async () => {
      await open({ 'GET /suppliers': [withBalance()] });
      card('Topix').getByText('$5.47');
      card('Topix').getByText(BALANCE.enough);
      card('Topix').getByText(BALANCE.checkedAt('2026-12-31 12:00'));
      card('LimbLox').getByText(BALANCE.unknown);
      expect(card('LimbLox').queryByText(BALANCE.enough)).toBeNull();
      cleanup();

      await open({ 'GET /suppliers': [withBalance({ balance_usd: '4.12', is_low: true })] });
      card('LimbLox').getByText('$4.12');
      card('LimbLox').getByText(BALANCE.low);
    });

    it('has a limit that an admin can change', async () => {
      const { user, requestsTo } = await open({
        'GET /suppliers': [withBalance()],
        'PATCH /suppliers/topix': [
          fail(400, 'VALIDATION_FAILED', { details: { low_balance_usd: ['x'] } }),
          ok({ data: { balance_usd: '5.47', checked_at: null, low_balance_usd: '10.00', is_low: true } }),
        ],
      });
      const field = card('Topix').getByLabelText(BALANCE.limit);
      const save = card('Topix').getByRole('button', { name: `${kmAdmin.common.save} Topix ${BALANCE.limit}` });
      expect(save.disabled).toBe(true);

      await user.clear(field);
      await user.type(field, 'much');
      await user.click(save);
      await card('Topix').findByText(BALANCE.limitRule);

      await user.clear(field);
      await user.type(field, '10');
      await user.click(save);
      await screen.findByText(BALANCE.saved('Topix'));
      expect(requestsTo('PATCH /suppliers/topix').map(({ body }) => body)).toEqual([{ low_balance_usd: 'much' }, { low_balance_usd: '10' }]);
      // Topix tells us the balance itself.
      expect(card('Topix').queryByLabelText(BALANCE.current)).toBeNull();
    });

    it('comes from the owner when the supplier cannot tell it', async () => {
      const gameCore = (balance) => ok({
        data: [
          { ...supplier('gamecore', 'GameCore', 0, 0), balance: { balance_usd: balance, checked_at: null, low_balance_usd: '5.00', is_low: false, is_counted: true } },
        ],
      });
      const { user, requestsTo } = await open({
        'GET /suppliers': [gameCore(null), gameCore('50.00')],
        'PATCH /suppliers/gamecore': [ok({ data: { balance_usd: '50.00', checked_at: null, low_balance_usd: '5.00', is_low: false, is_counted: true } })],
      });
      card('GameCore').getByText(BALANCE.notEntered);
      card('GameCore').getByText(BALANCE.currentHint);

      await user.type(card('GameCore').getByLabelText(BALANCE.current), '50');
      await user.click(card('GameCore').getByRole('button', { name: `${kmAdmin.common.save} GameCore ${BALANCE.current}` }));

      await screen.findByText(BALANCE.currentSaved('GameCore'));
      await card('GameCore').findByText('$50.00');
      expect(requestsTo('PATCH /suppliers/gamecore').map(({ body }) => body)).toEqual([{ balance_usd: '50' }]);
      expect(card('GameCore').getByLabelText(BALANCE.current).value).toBe('50.00');
    });
  });

  it('never shows the shared pool as a number of packages', async () => {
    await open();
    const [, limblox, topix] = screen.getAllByRole('row');

    within(limblox).getByText('instant_transfer');
    within(limblox).getByText('ស្តុករួម៖ 100 Robux ក្នុងមួយការលក់');
    within(limblox).getByText(TEXTS.states.unverified);
    expect(within(limblox).queryByText(TEXTS.duplicate)).toBeNull();
    within(topix).getByText(kmAdmin.packages.inactive);
    within(topix).getByText(TEXTS.duplicate);
    within(topix).getByText('Admin · 2026-12-28 19:00');
  });

  it('filters the list from the first page again', async () => {
    const { user, requestsTo } = await open({}, '/admin/suppliers?game=roblox&page=2');
    expect(requestsTo('GET /inventory/mappings')[0].params).toEqual({ game: 'roblox', page: '2' });

    await user.selectOptions(screen.getByLabelText(kmAdmin.order.supplier), 'LimbLox');
    await screen.findByRole('table', { name: TEXTS.mappings });
    expect(requestsTo('GET /inventory/mappings')[1].params).toEqual({ supplier: 'limblox', game: 'roblox' });
  });

  it('verifies a mapping with the SKU that the admin has seen', async () => {
    const { user, requestsTo } = await open({
      'GET /suppliers': [SUPPLIERS, ok({ data: [supplier('topix', 'Topix', 2, 0), supplier('limblox', 'LimbLox', 0, 1)] })],
      'GET /inventory/mappings': [list([LIMBLOX]), list([{ ...LIMBLOX, state: 'verified', verified_by: 'Admin', verified_at: '2026-12-28T12:00:00Z' }])],
      'PATCH /inventory/mappings/5': [ok({ data: { ...LIMBLOX, state: 'verified' } })],
    });
    await openCheck(user);
    const dialog = screen.getByRole('dialog', { name: TEXTS.checkTitle });
    within(dialog).getByText('robux_viaid:100');
    within(dialog).getByText(TEXTS.poolHint);

    await user.selectOptions(within(dialog).getByLabelText(kmAdmin.common.status), TEXTS.states.verified);
    await user.type(within(dialog).getByLabelText(TEXTS.region), ' Global ');
    await user.click(within(dialog).getByRole('button', { name: kmAdmin.common.save }));

    await screen.findByText(kmAdmin.packages.saved('100 Robux'));
    await screen.findByText('Admin · 2026-12-28 19:00');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(requestsTo('PATCH /inventory/mappings/5')[0].body).toEqual({
      state: 'verified',
      primary_sku: 'robux_viaid:100',
      region: 'Global',
      note: null,
    });
    const card = screen.getByRole('heading', { name: 'LimbLox' }).closest('section');
    await waitFor(() => expect(within(card).getByText(TEXTS.states.verified).nextSibling.textContent).toBe('1'));
  });

  it('explains that the SKU has changed, and keeps the input after a lost connection', async () => {
    const { user } = await open({ 'PATCH /inventory/mappings/5': [fail(409, 'MAPPING_OUTDATED'), OFFLINE] });
    await openCheck(user);
    await user.type(screen.getByLabelText(TEXTS.note), 'Checked');
    const save = screen.getByRole('button', { name: kmAdmin.common.save });

    await user.click(save);
    expect((await screen.findByRole('alert')).textContent).toBe(TEXTS.errors.MAPPING_OUTDATED);
    await user.click(save);
    await screen.findByText(km.errors.NETWORK_ERROR);
    expect(screen.getByLabelText(TEXTS.note).value).toBe('Checked');
  });

  it('goes to the last page when the last mapping of a page no longer fits the filter', async () => {
    const { requestsTo } = await open(
      { 'GET /inventory/mappings': [list([], { current_page: 2, total: 20 }), list([LIMBLOX], { total: 20 })] },
      '/admin/suppliers?state=unverified&page=2',
    );

    expect(requestsTo('GET /inventory/mappings').map(({ params }) => params.page)).toEqual(['2', '1']);
  });

  it('says why the list is empty, and offers a new try after an error', async () => {
    const { user } = openAdmin('/admin/suppliers', {
      'GET /suppliers': [fail(500, 'SERVER_ERROR'), SUPPLIERS],
      'GET /inventory/mappings': [list([])],
    });
    await screen.findByText(TEXTS.none);

    await user.click(await screen.findByRole('button', { name: km.common.tryAgain }));
    await screen.findByRole('heading', { name: 'LimbLox' });
  });
});
