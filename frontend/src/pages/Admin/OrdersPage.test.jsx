import { fireEvent, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import { ORDER, orderList } from '../../testing/adminData';
import { OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const COMPLETED = { ...ORDER, id: 8, order_number: 'TKH-20250101-0008', status: 'completed', profit_usd: '-0.11' };

describe('orders', () => {
  it('lists the orders', async () => {
    openAdmin('/admin/orders', { 'GET /orders': [orderList([COMPLETED, ORDER])] });

    const [, first, second] = within(await screen.findByRole('table', { name: 'Orders' })).getAllByRole('row');
    expect([...first.cells].map((cell) => cell.textContent)).toEqual([
      'TKH-20250101-0008',
      'Completed',
      '56 DiamondsMobile Legends',
      'ProGamerKH123456789 (1234)',
      '$0.99 / 4,000៛',
      '-$0.11',
      '2025-01-01 19:00',
    ]);
    within(second).getByText('Manual review');
    expect(within(second).queryByText('Payment problem')).toBeNull();
    screen.getByText('2 orders');
    expect(screen.queryByRole('navigation', { name: 'Pages' })).toBeNull();
  });

  it('marks an order with a wrong payment', async () => {
    openAdmin('/admin/orders', { 'GET /orders': [orderList([{ ...COMPLETED, payment_mismatch_flag: true }])] });

    const table = await screen.findByRole('table', { name: 'Orders' });
    within(table).getByText('Completed');
    within(table).getByText('Payment problem');
  });

  it('filters the list and keeps the filters on the next page', async () => {
    const { user, requestsTo } = openAdmin('/admin/orders', {
      'GET /orders': [orderList([ORDER], { total: 45, last_page: 3 }), orderList([ORDER], { total: 21, last_page: 2 })],
    });
    await screen.findByText('Page 1 of 3');
    expect(requestsTo('GET /orders')[0].params).toEqual({});

    await user.selectOptions(screen.getByLabelText('Status'), 'Manual review');
    await user.selectOptions(screen.getByLabelText('Game'), 'Mobile Legends');
    fireEvent.change(screen.getByLabelText('From (KH time)'), { target: { value: '2025-01-01' } });
    fireEvent.change(screen.getByLabelText('To (KH time)'), { target: { value: '2025-01-31' } });
    expect(requestsTo('GET /orders')).toHaveLength(1);
    await user.click(screen.getByRole('button', { name: 'Filter' }));
    await screen.findByText('Page 1 of 2');

    const filters = { status: 'manual_review', game: 'mlbb', from: '2025-01-01', to: '2025-01-31' };
    expect(requestsTo('GET /orders')[1].params).toEqual(filters);

    await user.click(screen.getByRole('button', { name: 'Next' }));
    await screen.findByRole('table');
    expect(requestsTo('GET /orders')[2].params).toEqual({ ...filters, page: '2' });
    expect(screen.getByLabelText('Status').value).toBe('manual_review');

    await user.click(screen.getByRole('button', { name: 'Reset' }));
    await screen.findByRole('table');
    expect(requestsTo('GET /orders')[3].params).toEqual({});
    expect(screen.getByLabelText('Status').value).toBe('');
  });

  it('shows and filters the orders of a game without zones', async () => {
    const freeFireOrder = { ...ORDER, game: 'freefire', package_name: '100 Diamonds', player_id: '1234567890', zone_id: null };
    const { user, requestsTo } = openAdmin('/admin/orders', { 'GET /orders': [orderList([freeFireOrder])] });
    const row = (await screen.findByRole('link', { name: ORDER.order_number })).closest('tr');
    expect(row.cells[2].textContent).toBe('100 DiamondsFree Fire');
    expect(row.cells[3].textContent).toBe('ProGamerKH1234567890');

    await user.selectOptions(screen.getByLabelText('Game'), 'Free Fire');
    await user.click(screen.getByRole('button', { name: 'Filter' }));
    await screen.findByRole('table');
    expect(requestsTo('GET /orders')[1].params).toEqual({ game: 'freefire' });
  });

  it('finds an order number typed with spaces around it', async () => {
    const { user, requestsTo } = openAdmin('/admin/orders?page=3', { 'GET /orders': [orderList([])] });
    await screen.findByText('No orders match these filters.');

    await user.type(screen.getByLabelText('Order number'), ' TKH-20250101-0007 {Enter}');
    await screen.findByText('No orders match these filters.');
    expect(requestsTo('GET /orders')[1].params).toEqual({ order_number: 'TKH-20250101-0007' });
    expect(document.activeElement).toBe(screen.getByLabelText('Order number'));
  });

  it('opens an order from its row and leads back to the same list', async () => {
    const { user, requestsTo } = openAdmin('/admin/orders?status=manual_review', {
      'GET /orders': [orderList([ORDER])],
      'GET /orders/7': [ok({ data: { ...ORDER, failure_reason: 'late_payment', transactions: [] } })],
    });
    await user.click(await screen.findByText('56 Diamonds'));
    await screen.findByRole('heading', { name: 'TKH-20250101-0007' });

    await user.click(screen.getByRole('link', { name: 'Back to orders' }));
    await screen.findByRole('table', { name: 'Orders' });
    expect(requestsTo('GET /orders')[1].params).toEqual({ status: 'manual_review' });
  });

  it('goes to the last page when the opened page no longer exists', async () => {
    const { requestsTo } = openAdmin('/admin/orders?status=manual_review&page=2', {
      'GET /orders': [
        orderList([], { current_page: 2, total: 20, last_page: 1 }),
        orderList([ORDER], { total: 20, last_page: 1 }),
      ],
    });

    await screen.findByRole('table', { name: 'Orders' });
    expect(requestsTo('GET /orders').map(({ params }) => params)).toEqual([
      { status: 'manual_review', page: '2' },
      { status: 'manual_review', page: '1' },
    ]);
  });

  it('refreshes the list and offers a new try after an error', async () => {
    const { user } = openAdmin('/admin/orders', { 'GET /orders': [orderList([]), OFFLINE, orderList([ORDER])] });
    await user.click(await screen.findByRole('button', { name: 'Refresh' }));
    expect((await screen.findByRole('alert')).textContent).toContain(km.errors.NETWORK_ERROR);

    await user.click(screen.getByRole('button', { name: km.common.tryAgain }));
    await screen.findByText('1 order');
  });
});
