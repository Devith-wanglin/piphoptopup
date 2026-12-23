import { fireEvent, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import km from '../../locales/km';
import { fail, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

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
});

describe('daily report', () => {
  it('starts with the current day in Cambodia', async () => {
    const { requestsTo } = openAdmin('/admin/reports', { 'GET /reports/daily': [ok({ data: REPORT })] });
    await screen.findByText('Completed on this day');

    expect(new Date().getDate()).toBe(31);
    expect(screen.getByLabelText('Date').value).toBe('2025-01-01');
    expect(requestsTo('GET /reports/daily')[0].params).toEqual({ date: '2025-01-01' });
    screen.getByText('A day runs from midnight to midnight in Cambodia.');
    expect(['Revenue', 'Cost', 'Profit', 'Completed orders', 'In manual review', 'Failed or never paid'].map(tile)).toEqual([
      '$1,234.50',
      '$1,300.00',
      '-$65.50',
      '12',
      '1',
      '3',
    ]);
    const [, game] = within(screen.getByRole('table', { name: 'Completed orders by game' })).getAllByRole('row');
    expect([...game.cells].map((cell) => cell.textContent)).toEqual([
      'Mobile Legends',
      '12',
      '$1,234.50',
      '-$65.50',
    ]);
  });

  it('loads another day', async () => {
    const { requestsTo } = openAdmin('/admin/reports', {
      'GET /reports/daily': [ok({ data: REPORT }), fail(500, 'SERVER_ERROR'), ok({ data: EMPTY })],
    });
    await screen.findByText('Completed on this day');

    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '2024-12-31' } });
    expect(screen.queryByText('$1,234.50')).toBeNull();
    fireEvent.click(await screen.findByRole('button', { name: km.common.tryAgain }));

    await screen.findByText('No order was completed on this day.');
    expect(tile('Profit')).toBe('$0.00');
    expect(requestsTo('GET /reports/daily').map(({ params }) => params.date)).toEqual([
      '2025-01-01',
      '2024-12-31',
      '2024-12-31',
    ]);
  });

  it('sends no request without a date', async () => {
    const { requestsTo } = openAdmin('/admin/reports', { 'GET /reports/daily': [ok({ data: REPORT })] });
    await screen.findByText('Completed on this day');
    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '' } });

    screen.getByText('Choose a date.');
    expect(requestsTo('GET /reports/daily')).toHaveLength(1);
  });
});
