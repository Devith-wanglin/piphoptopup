import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';
// The report loads this file on demand. Loading it here keeps the test of the chart from waiting for it.
import './GameChart';

const REPORT = {
  date: '2025-01-01',
  currency: 'USD',
  orders_completed: 12,
  orders_manual_review: 1,
  orders_failed: 3,
  revenue_usd: '1234.50',
  cost_usd: '1300.00',
  profit_usd: '-65.50',
  by_game: { mlbb: { orders: 12, revenue_usd: '1234.50', profit_usd: '-65.50' } },
};
const EMPTY = {
  ...REPORT,
  orders_completed: 0,
  orders_manual_review: 0,
  orders_failed: 0,
  revenue_usd: '0.00',
  cost_usd: '0.00',
  profit_usd: '0.00',
  by_game: {},
};

const tile = (label) => screen.getByText(label, { selector: 'dt' }).nextSibling.textContent;

beforeEach(() => {
  // In Cambodia this is already 00:30 on 1 January, whatever the clock of the admin says.
  vi.stubEnv('TZ', 'America/New_York');
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2024-12-31T17:30:00Z') });
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('daily report', () => {
  it('starts with the current day in Cambodia', async () => {
    const { requestsTo } = openAdmin('/admin/reports', { 'GET /reports/daily': [ok({ data: REPORT })] });
    await screen.findByText(kmAdmin.report.completed);

    expect(new Date().getDate()).toBe(31);
    expect(screen.getByLabelText(kmAdmin.report.date).value).toBe('2025-01-01');
    expect(requestsTo('GET /reports/daily')[0].params).toEqual({ date: '2025-01-01' });
    screen.getByText(kmAdmin.report.dayHint);
    const { revenue, cost, profit } = kmAdmin.common;
    const { completedOrders, failed } = kmAdmin.report;
    expect([revenue, cost, profit, completedOrders, kmAdmin.codes.manual_review, failed].map(tile)).toEqual([
      '$1,234.50',
      '$1,300.00',
      '-$65.50',
      '12',
      '1',
      '3',
    ]);
    const [, game] = within(screen.getByRole('table', { name: kmAdmin.report.completedByGame })).getAllByRole('row');
    expect([...game.cells].map((cell) => cell.textContent)).toEqual([
      'Mobile Legends',
      '12',
      '$1,234.50',
      '-$65.50',
    ]);
  });

  it('compares the games in a chart when there are two', async () => {
    // jsdom has no layout, and a chart without a size draws nothing.
    vi.spyOn(Element.prototype, 'clientWidth', 'get').mockReturnValue(600);
    vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(256);
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} });
    const byGame = { ...REPORT.by_game, freefire: { orders: 2, revenue_usd: '10.00', profit_usd: '1.50' } };
    openAdmin('/admin/reports', { 'GET /reports/daily': [ok({ data: { ...REPORT, by_game: byGame } })] });
    await screen.findByRole('table', { name: kmAdmin.report.completedByGame });

    await waitFor(() => expect(document.querySelectorAll('.recharts-bar-rectangle')).toHaveLength(4));
    const ticks = [...document.querySelectorAll('.recharts-cartesian-axis-tick-value')].map((tick) => tick.textContent);
    expect(ticks).toContain('$0');
    expect(ticks.some((tick) => tick.startsWith('-$'))).toBe(true);
  });

  it('draws no chart for one game', async () => {
    openAdmin('/admin/reports', { 'GET /reports/daily': [ok({ data: REPORT })] });
    await screen.findByRole('table', { name: kmAdmin.report.completedByGame });

    expect(document.querySelector('[class*=recharts]')).toBeNull();
  });

  it('loads another day', async () => {
    const { requestsTo } = openAdmin('/admin/reports', {
      'GET /reports/daily': [ok({ data: REPORT }), fail(500, 'SERVER_ERROR'), ok({ data: EMPTY })],
    });
    await screen.findByText(kmAdmin.report.completed);

    fireEvent.change(screen.getByLabelText(kmAdmin.report.date), { target: { value: '2024-12-31' } });
    expect(screen.queryByText('$1,234.50')).toBeNull();
    fireEvent.click(await screen.findByRole('button', { name: km.common.tryAgain }));

    await screen.findByText(kmAdmin.report.noneCompleted);
    expect(tile(kmAdmin.common.profit)).toBe('$0.00');
    expect(requestsTo('GET /reports/daily').map(({ params }) => params.date)).toEqual([
      '2025-01-01',
      '2024-12-31',
      '2024-12-31',
    ]);
  });

  it('sends no request without a date', async () => {
    const { requestsTo } = openAdmin('/admin/reports', { 'GET /reports/daily': [ok({ data: REPORT })] });
    await screen.findByText(kmAdmin.report.completed);
    fireEvent.change(screen.getByLabelText(kmAdmin.report.date), { target: { value: '' } });

    screen.getByText(kmAdmin.report.chooseDate);
    expect(requestsTo('GET /reports/daily')).toHaveLength(1);
  });
});
