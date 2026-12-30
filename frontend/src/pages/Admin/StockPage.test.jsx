import { act, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';
// The page loads the charts on demand. Loading them here keeps the tests from waiting for them.
import './StockCharts';

const TEXTS = kmAdmin.stock;
const STATUSES = ['IN_STOCK', 'LOW_STOCK', 'OUT_OF_STOCK', 'UNKNOWN', 'API_ERROR'];

const POOL = {
  status: 'IN_STOCK',
  reason: 'shared_pool',
  quantity: 14500,
  max_per_order: 5000,
  cost_usd: '5.8000',
  observed_at: '2026-12-28T12:00:00Z',
  attempted_at: '2026-12-28T12:00:00Z',
  is_stale: false,
  low_stock: 5000,
};
const TOPIX = {
  code: 'topix',
  name: 'Topix',
  health: 'HEALTHY',
  last_error: null,
  last_attempt_at: '2026-12-28T12:00:00Z',
  last_success_at: '2026-12-28T12:00:00Z',
  latency_ms: 1240,
  is_syncing: false,
  fresh_minutes: 90,
  counts: STATUSES.map((status) => ({ status, total: { UNKNOWN: 135, OUT_OF_STOCK: 1 }[status] ?? 0 })),
  stale: 0,
  pool: null,
};
const LIMBLOX = { ...TOPIX, code: 'limblox', name: 'LimbLox', latency_ms: 310, fresh_minutes: 5, pool: POOL };
const summary = (changes = {}, isAutomatic = true) =>
  ok({ data: { is_automatic: isAutomatic, suppliers: [TOPIX, { ...LIMBLOX, ...changes }] } });

const ITEM = {
  id: 5,
  supplier: 'limblox',
  package: { id: 40, name: '500 Robux', game: 'roblox', primary_sku: 'robux_viaid:500', is_active: true },
  product_code: 'instant_transfer',
  is_shared_pool: true,
  pool_units: 500,
  exceeds_pool: false,
  mapping_state: 'unverified',
  ...POOL,
};
const LISTED = {
  ...ITEM,
  id: 6,
  supplier: 'topix',
  package: { id: 41, name: '86 Diamonds', game: 'mlbb', primary_sku: 'mlbb:86', is_active: true },
  product_code: 'mlbb:86',
  is_shared_pool: false,
  pool_units: null,
  status: 'UNKNOWN',
  reason: 'listed',
  quantity: null,
  max_per_order: null,
  cost_usd: '1.2500',
};
const list = (rows, meta = {}) => ok({ data: rows, meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1, ...meta } });

const none = { checks: 0, failed: 0, latency_ms: null };
const TRENDS = ok({
  data: {
    pool: [
      { at: '2026-12-28T10:00:00Z', quantity: 14500 },
      { at: '2026-12-28T11:00:00Z', quantity: null },
      { at: '2026-12-28T12:00:00Z', quantity: 3000 },
    ],
    low_stock: 5000,
    checks: [
      { at: '2026-12-28T10:00:00Z', topix: { checks: 2, failed: 0, latency_ms: 1200 }, limblox: { checks: 60, failed: 0, latency_ms: 300 } },
      { at: '2026-12-28T11:00:00Z', topix: none, limblox: { checks: 9, failed: 9, latency_ms: null } },
    ],
  },
});
const NO_TRENDS = ok({ data: { pool: [], low_stock: 5000, checks: [{ at: '2026-12-28T10:00:00Z', topix: none, limblox: none }] } });

const run = (changes) => ({ id: 1, status: 'succeeded', error_category: null, products_changed: 0, ...changes });

const open = async (answers, path = '/admin/inventory') => {
  const page = openAdmin(path, {
    'GET /inventory/summary': [summary()],
    'GET /inventory/trends': [NO_TRENDS],
    'GET /inventory/items': [list([ITEM, LISTED])],
    ...answers,
  });
  await screen.findByRole('heading', { name: 'LimbLox' });

  return page;
};
const card = (name) => within(screen.getByRole('heading', { name }).closest('section'));
const checkButton = (name) => card(name).getByRole('button', { name: `${TEXTS.checkNow} ${name}` });

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('stock monitoring', () => {
  it('shows health and stock apart, and the pool as a stock of the market', async () => {
    await open({ 'GET /inventory/summary': [summary({ pool: { ...POOL, status: 'OUT_OF_STOCK', quantity: 0, max_per_order: 0 } })] });

    card('LimbLox').getByText(TEXTS.apiHealth(TEXTS.healths.HEALTHY));
    card('LimbLox').getByText(TEXTS.statuses.OUT_OF_STOCK);
    card('LimbLox').getByText('0 Robux');
    card('LimbLox').getByText('Instant Transfer');
    card('LimbLox').getByText(TEXTS.marketPoolHint('5,000 Robux'));
    expect(card('Topix').getByText(TEXTS.statuses.UNKNOWN).nextSibling.textContent).toBe('135');
    expect(screen.queryByText(TEXTS.notAutomatic)).toBeNull();
  });

  it('shows the stock of every route apart, and which one is stopped', async () => {
    const pool = (route, name, changes) => ({ ...POOL, route, name, is_paused: false, ...changes });
    await open({
      'GET /inventory/summary': [
        summary({
          pools: [
            pool('instant_transfer', 'Instant Transfer', { status: 'OUT_OF_STOCK', quantity: 0, max_per_order: 0, cost_usd: null }),
            pool('group_payout', 'Group Payout', { quantity: 122426, max_per_order: 50000, cost_usd: '8.0000', is_paused: true }),
            pool('gamepass', 'Gamepass', { quantity: null, max_per_order: 14206, cost_usd: '8.5700' }),
          ],
        }),
      ],
    });

    card('LimbLox').getByText('0 Robux');
    card('LimbLox').getByText('122,426 Robux');
    card('LimbLox').getByText(TEXTS.noQuantity);
    card('LimbLox').getByText(`${TEXTS.maxPerOrder('14,206 Robux')} · ${TEXTS.poolCost('$8.57')}`);
    expect(card('LimbLox').getAllByText(kmAdmin.packages.paused)).toHaveLength(1);
    expect(card('LimbLox').getByText(kmAdmin.packages.paused).closest('p').textContent).toContain('Group Payout');
  });

  it('loads the cards again every minute, but not while nobody sees the page', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const { requestsTo } = await open({
      'GET /inventory/summary': [summary({ pool: { ...POOL, status: 'OUT_OF_STOCK', quantity: 0 } }), summary()],
    });
    await act(() => vi.advanceTimersByTimeAsync(60_000));
    card('LimbLox').getByText('14,500 Robux');
    expect(requestsTo('GET /inventory/summary')).toHaveLength(2);
    // The list and the charts stay as they are, because somebody may be reading them.
    expect(requestsTo('GET /inventory/items')).toHaveLength(1);

    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    await act(() => vi.advanceTimersByTimeAsync(180_000));
    expect(requestsTo('GET /inventory/summary')).toHaveLength(2);
  });

  it('marks old numbers after a failed check', async () => {
    await open({
      'GET /inventory/summary': [
        summary({ health: 'UNAVAILABLE', last_error: 'timeout', pool: { ...POOL, status: 'API_ERROR', reason: 'timeout', is_stale: true } }, false),
      ],
    });

    card('LimbLox').getByText(TEXTS.apiHealth(TEXTS.healths.UNAVAILABLE));
    card('LimbLox').getByText(TEXTS.statuses.API_ERROR);
    card('LimbLox').getByText(`${TEXTS.reasons.timeout} · ${TEXTS.lastKnown}`);
    card('LimbLox').getByText(TEXTS.stale);
    expect(card('LimbLox').queryByText(TEXTS.statuses.OUT_OF_STOCK)).toBeNull();
    screen.getByText(TEXTS.notAutomatic);
  });

  it('lists a product of Topix as listed with an unknown stock', async () => {
    await open({ 'GET /inventory/items': [list([{ ...ITEM, exceeds_pool: true }, LISTED, { ...LISTED, id: 7, observed_at: null, cost_usd: null, reason: null, is_stale: true }])] });
    const [, robux, listed, unchecked] = within(await screen.findByRole('table', { name: kmAdmin.nav.stock })).getAllByRole('row');

    within(robux).getByText('14,500 Robux');
    within(robux).getByText(TEXTS.sharedByAll);
    within(robux).getByText(TEXTS.exceedsPool);
    within(robux).getByText(TEXTS.poolCost('$5.80'));
    within(listed).getByText(TEXTS.statuses.UNKNOWN);
    within(listed).getByText(TEXTS.reasons.listed);
    within(listed).getByText(TEXTS.noQuantity);
    within(listed).getByText('$1.25');
    within(listed).getByText('2026-12-28 19:00');
    within(unchecked).getByText(TEXTS.neverChecked);
    expect(within(listed).getByRole('link').getAttribute('href')).toBe('/admin/inventory/history?q=mlbb%3A86&supplier=topix');
  });

  it('searches and filters on the server', async () => {
    const { user, requestsTo } = await open({}, '/admin/inventory?page=2');
    await screen.findByRole('table', { name: kmAdmin.nav.stock });
    const params = () => requestsTo('GET /inventory/items').at(-1).params;
    expect(params()).toEqual({ page: '2' });

    await user.type(screen.getByLabelText(TEXTS.search), ' viaid:5 {Enter}');
    await waitFor(() => expect(params()).toEqual({ q: 'viaid:5' }));
    await user.selectOptions(screen.getByLabelText(TEXTS.freshness), TEXTS.stale);
    await waitFor(() => expect(params()).toEqual({ q: 'viaid:5', freshness: 'stale' }));
    await user.selectOptions(screen.getByLabelText(kmAdmin.common.status), TEXTS.statuses.LOW_STOCK);
    await waitFor(() => expect(params()).toEqual({ q: 'viaid:5', freshness: 'stale', status: 'LOW_STOCK' }));
    // The filters of the list do not load the rest of the page again.
    expect(requestsTo('GET /inventory/summary')).toHaveLength(1);
  });

  it('waits for the real result of a check and then loads the new data', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, advanceTimeDelta: 20 });
    const { user, requestsTo } = await open({
      'GET /inventory/summary': [summary(), summary({ pool: { ...POOL, quantity: 3000, status: 'LOW_STOCK' } })],
      'POST /suppliers/limblox/refresh': [ok({ data: [run({ status: 'queued' })] }, 202)],
      'GET /suppliers/limblox/runs': [ok({ data: [run({ status: 'running' })] }), ok({ data: [run({ products_changed: 1 })] })],
    });
    await user.click(checkButton('LimbLox'));

    const button = await card('LimbLox').findByRole('button', { name: `${TEXTS.checking} LimbLox` });
    expect(button.disabled).toBe(true);
    expect(card('LimbLox').queryByText(TEXTS.result(1, 1))).toBeNull();
    await act(() => vi.advanceTimersByTimeAsync(2100));

    await card('LimbLox').findByText(TEXTS.result(1, 1));
    card('LimbLox').getByText(TEXTS.changed(1));
    await card('LimbLox').findByText('3,000 Robux');
    expect(requestsTo('GET /suppliers/limblox/runs')[0].params).toEqual({ ids: [1] });
    expect(requestsTo('GET /inventory/items')).toHaveLength(2);
    expect(requestsTo('GET /inventory/trends')).toHaveLength(2);
  });

  it('says which part of a check has failed', async () => {
    const { user } = await open({
      'POST /suppliers/topix/refresh': [ok({ data: [1, 2, 3].map((id) => run({ id, status: 'queued' })) }, 202)],
      'GET /suppliers/topix/runs': [
        ok({
          data: [
            run({ id: 1 }),
            run({ id: 2, status: 'skipped', error_category: 'rate_budget' }),
            run({ id: 3, status: 'failed', error_category: 'timeout' }),
          ],
        }),
      ],
    });
    await user.click(checkButton('Topix'));

    await card('Topix').findByText(TEXTS.result(1, 3));
    card('Topix').getByText(TEXTS.reasons.rate_budget);
    card('Topix').getByText(TEXTS.reasons.timeout);
  });

  it.each([
    ['another check is running', fail(409, 'SYNC_IN_PROGRESS'), TEXTS.errors.SYNC_IN_PROGRESS],
    ['it was checked a moment ago', fail(429, 'RATE_LIMITED'), TEXTS.errors.RATE_LIMITED],
    ['the connection is lost', OFFLINE, km.errors.NETWORK_ERROR],
  ])('explains when %s', async (_, answer, message) => {
    const { user } = await open({ 'POST /suppliers/topix/refresh': [answer] });
    await user.click(checkButton('Topix'));

    expect((await card('Topix').findByRole('alert')).textContent).toBe(message);
    expect(checkButton('Topix').disabled).toBe(false);
  });

  it('draws the charts, and has the same numbers in tables', async () => {
    // jsdom has no layout, and a chart without a size draws nothing.
    vi.spyOn(Element.prototype, 'clientWidth', 'get').mockReturnValue(600);
    vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(256);
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} });
    const { user, requestsTo } = await open({ 'GET /inventory/trends': [TRENDS] });

    // The pool and two suppliers. Only LimbLox has failed checks.
    await waitFor(() => expect(document.querySelectorAll('.recharts-line-curve').length).toBeGreaterThanOrEqual(2));
    screen.getByText(TEXTS.failedChart);
    screen.getByText(TEXTS.lowLine('5,000 Robux'));
    expect(screen.queryByText(TEXTS.noFailed)).toBeNull();

    const details = screen.getByText(TEXTS.asTable).closest('details');
    act(() => {
      details.open = true;
      details.dispatchEvent(new Event('toggle'));
    });
    const pool = await screen.findByRole('table', { name: TEXTS.poolChart });
    expect(within(pool).getAllByRole('row').slice(1).map((row) => row.cells[1].textContent)).toEqual([
      '14,500 Robux',
      TEXTS.statuses.API_ERROR,
      '3,000 Robux',
    ]);
    const checks = within(screen.getByRole('table', { name: TEXTS.checks })).getAllByRole('row');
    expect([...checks[2].cells].map((cell) => cell.textContent)).toEqual(['2026-12-28 18:00', '-', '0 / 0', '-', '9 / 9']);

    await user.click(screen.getByRole('radio', { name: TEXTS.lastWeek }));
    await waitFor(() => expect(requestsTo('GET /inventory/trends').at(-1).params).toEqual({ range: '7d' }));
  });

  it('has a state for every part that is empty, broken or forbidden', async () => {
    const { user } = openAdmin('/admin/inventory', {
      'GET /inventory/summary': [fail(500, 'SERVER_ERROR'), summary()],
      'GET /inventory/trends': [NO_TRENDS],
      'GET /inventory/items': [list([])],
    });
    await screen.findByText(TEXTS.none);
    await screen.findByText(TEXTS.noTrends);
    await user.click(await screen.findByRole('button', { name: km.common.tryAgain }));
    await screen.findByRole('heading', { name: 'LimbLox' });
  });

  it('shows no data to an account without access', async () => {
    const forbidden = [fail(403, 'FORBIDDEN')];
    openAdmin('/admin/inventory', {
      'GET /inventory/summary': forbidden,
      'GET /inventory/trends': [...forbidden],
      'GET /inventory/items': [...forbidden],
    });

    await waitFor(() => expect(screen.getAllByText(km.errors.FORBIDDEN)).toHaveLength(3));
    expect(screen.queryByRole('button', { name: km.common.tryAgain })).toBeNull();
  });
});

describe('stock history', () => {
  const CHANGE = {
    id: 9,
    supplier: 'limblox',
    product_code: 'instant_transfer',
    is_shared_pool: true,
    packages: ['100 Robux', '200 Robux', '500 Robux', '1000 Robux', '2000 Robux'],
    kind: 'status',
    previous_status: 'IN_STOCK',
    status: 'LOW_STOCK',
    reason: 'shared_pool',
    quantity: 3000,
    cost_usd: '5.8000',
    observed_at: '2026-12-28T12:00:00Z',
  };

  it('shows what has changed', async () => {
    const cost = { ...CHANGE, id: 8, supplier: 'topix', product_code: 'mlbb:86', is_shared_pool: false, packages: ['86 Diamonds'], kind: 'cost', status: 'UNKNOWN', previous_status: 'UNKNOWN', reason: 'listed', quantity: null, cost_usd: '1.3000' };
    openAdmin('/admin/inventory/history', { 'GET /inventory/history': [list([CHANGE, cost])] });
    const [, pool, price] = within(await screen.findByRole('table', { name: kmAdmin.nav.stockHistory })).getAllByRole('row');

    within(pool).getByText(TEXTS.statuses.IN_STOCK);
    within(pool).getByText(TEXTS.statuses.LOW_STOCK);
    within(pool).getByText('100 Robux, 200 Robux, 500 Robux និង 2 ទៀត');
    within(pool).getByText('3,000 Robux');
    within(pool).getByText(TEXTS.sharedByAll);
    within(price).getByText(TEXTS.newCost);
    within(price).getByText('$1.30');
    expect(screen.getByRole('link', { current: 'page' }).textContent).toBe(kmAdmin.nav.stockHistory);
  });

  it('starts with the filters of the link and changes them on the server', async () => {
    const { user, requestsTo } = openAdmin('/admin/inventory/history?q=mlbb%3A86&supplier=topix', {
      'GET /inventory/history': [list([CHANGE], { total: 45, last_page: 3 }), list([CHANGE], { current_page: 2, total: 45, last_page: 3 }), list([])],
    });
    await screen.findByRole('table');
    expect(requestsTo('GET /inventory/history')[0].params).toEqual({ q: 'mlbb:86', supplier: 'topix' });
    expect(screen.getByLabelText(TEXTS.search).value).toBe('mlbb:86');

    await user.click(screen.getByRole('button', { name: km.common.nextPage }));
    await screen.findByText('ទំព័រទី 2 នៃ 3');
    await user.selectOptions(screen.getByLabelText(TEXTS.newStatus), TEXTS.statuses.OUT_OF_STOCK);
    await screen.findByText(TEXTS.noHistory);
    expect(requestsTo('GET /inventory/history').slice(1).map(({ params }) => params)).toEqual([
      { q: 'mlbb:86', supplier: 'topix', page: '2' },
      { q: 'mlbb:86', supplier: 'topix', status: 'OUT_OF_STOCK' },
    ]);
  });
});
