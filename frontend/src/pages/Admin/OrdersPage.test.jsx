import { fireEvent, screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { ORDER, orderList } from '../../testing/adminData';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const COMPLETED = { ...ORDER, id: 8, order_number: 'TKH-20250101-0008', status: 'completed', profit_usd: '-0.11' };

afterEach(() => {
  vi.useRealTimers();
});

describe('orders', () => {
  it('lists the orders', async () => {
    openAdmin('/admin/orders', { 'GET /orders': [orderList([COMPLETED, ORDER])] });

    const [, first, second] = within(await screen.findByRole('table', { name: kmAdmin.nav.orders })).getAllByRole('row');
    expect([...first.cells].map((cell) => cell.textContent)).toEqual([
      'TKH-20250101-0008',
      'ជោគជ័យ',
      '56 DiamondsMobile Legends',
      'ProGamerKH123456789 (1234)',
      '$0.99 / 4,000៛',
      '-$0.11',
      '2025-01-01 19:00',
    ]);
    within(second).getByText(kmAdmin.codes.manual_review);
    expect(within(second).queryByText(kmAdmin.mismatch.label)).toBeNull();
    screen.getByText('ការបញ្ជាទិញចំនួន 2');
    expect(screen.queryByRole('navigation', { name: kmAdmin.common.pages })).toBeNull();
  });

  it('marks an order with a wrong payment', async () => {
    openAdmin('/admin/orders', { 'GET /orders': [orderList([{ ...COMPLETED, payment_mismatch_flag: true }])] });

    const table = await screen.findByRole('table', { name: kmAdmin.nav.orders });
    within(table).getByText(kmAdmin.codes.completed);
    within(table).getByText(kmAdmin.mismatch.label);
  });

  it('filters the list and keeps the filters on the next page', async () => {
    const { user, requestsTo } = openAdmin('/admin/orders', {
      'GET /orders': [orderList([ORDER], { total: 45, last_page: 3 }), orderList([ORDER], { total: 21, last_page: 2 })],
    });
    await screen.findByText('ទំព័រទី 1 នៃ 3');
    expect(requestsTo('GET /orders')[0].params).toEqual({});

    await user.selectOptions(screen.getByLabelText(kmAdmin.common.status), kmAdmin.codes.manual_review);
    await user.selectOptions(screen.getByLabelText(km.fields.game), 'Mobile Legends');
    fireEvent.change(screen.getByLabelText(kmAdmin.orders.from), { target: { value: '2025-01-01' } });
    fireEvent.change(screen.getByLabelText(kmAdmin.orders.to), { target: { value: '2025-01-31' } });
    expect(requestsTo('GET /orders')).toHaveLength(1);
    await user.click(screen.getByRole('button', { name: kmAdmin.orders.filter }));
    await screen.findByText('ទំព័រទី 1 នៃ 2');

    const filters = { status: 'manual_review', game: 'mlbb', from: '2025-01-01', to: '2025-01-31' };
    expect(requestsTo('GET /orders')[1].params).toEqual(filters);

    await user.click(screen.getByRole('button', { name: kmAdmin.common.nextPage }));
    await screen.findByRole('table');
    expect(requestsTo('GET /orders')[2].params).toEqual({ ...filters, page: '2' });
    expect(screen.getByLabelText(kmAdmin.common.status).value).toBe('manual_review');

    await user.click(screen.getByRole('button', { name: kmAdmin.orders.reset }));
    await screen.findByRole('table');
    expect(requestsTo('GET /orders')[3].params).toEqual({});
    expect(screen.getByLabelText(kmAdmin.common.status).value).toBe('');
  });

  it('shows and filters the orders of a game without zones', async () => {
    const freeFireOrder = { ...ORDER, game: 'freefire', package_name: '100 Diamonds', player_id: '1234567890', zone_id: null };
    const { user, requestsTo } = openAdmin('/admin/orders', { 'GET /orders': [orderList([freeFireOrder])] });
    const row = (await screen.findByRole('link', { name: ORDER.order_number })).closest('tr');
    expect(row.cells[2].textContent).toBe('100 DiamondsFree Fire');
    expect(row.cells[3].textContent).toBe('ProGamerKH1234567890');

    await user.selectOptions(screen.getByLabelText(km.fields.game), 'Free Fire');
    await user.click(screen.getByRole('button', { name: kmAdmin.orders.filter }));
    await screen.findByRole('table');
    expect(requestsTo('GET /orders')[1].params).toEqual({ game: 'freefire' });
  });

  it('finds an order number typed with spaces around it', async () => {
    const { user, requestsTo } = openAdmin('/admin/orders?page=3', { 'GET /orders': [orderList([])] });
    await screen.findByText(kmAdmin.orders.none);

    await user.type(screen.getByLabelText(km.fields.orderNumber), ' TKH-20250101-0007 {Enter}');
    await screen.findByText(kmAdmin.orders.none);
    expect(requestsTo('GET /orders')[1].params).toEqual({ order_number: 'TKH-20250101-0007' });
    expect(document.activeElement).toBe(screen.getByLabelText(km.fields.orderNumber));
  });

  it('opens an order from its row and leads back to the same list', async () => {
    const { user, requestsTo } = openAdmin('/admin/orders?status=manual_review', {
      'GET /orders': [orderList([ORDER])],
      'GET /orders/7': [ok({ data: { ...ORDER, failure_reason: 'late_payment', transactions: [] } })],
    });
    await user.click(await screen.findByText('56 Diamonds'));
    await screen.findByRole('heading', { name: 'TKH-20250101-0007' });

    await user.click(screen.getByRole('link', { name: kmAdmin.order.back }));
    await screen.findByRole('table', { name: kmAdmin.nav.orders });
    expect(requestsTo('GET /orders')[1].params).toEqual({ status: 'manual_review' });
  });

  it('goes to the last page when the opened page no longer exists', async () => {
    const { requestsTo } = openAdmin('/admin/orders?status=manual_review&page=2', {
      'GET /orders': [
        orderList([], { current_page: 2, total: 20, last_page: 1 }),
        orderList([ORDER], { total: 20, last_page: 1 }),
      ],
    });

    await screen.findByRole('table', { name: kmAdmin.nav.orders });
    expect(requestsTo('GET /orders').map(({ params }) => params)).toEqual([
      { status: 'manual_review', page: '2' },
      { status: 'manual_review', page: '1' },
    ]);
  });

  it('refreshes the list and offers a new try after an error', async () => {
    const { user } = openAdmin('/admin/orders', { 'GET /orders': [orderList([]), OFFLINE, orderList([ORDER])] });
    await user.click(await screen.findByRole('button', { name: kmAdmin.common.refresh }));
    expect((await screen.findByRole('alert')).textContent).toContain(km.errors.NETWORK_ERROR);

    await user.click(screen.getByRole('button', { name: km.common.tryAgain }));
    await screen.findByText(kmAdmin.orders.count(1));
  });

  it('keeps the list when a refresh fails, and says how old it is', async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2025-01-01T12:00:00Z') });
    const { user } = openAdmin('/admin/orders', { 'GET /orders': [orderList([ORDER]), OFFLINE, orderList([COMPLETED])] });
    await screen.findByText(kmAdmin.common.loadedAt('2025-01-01 19:00'));

    vi.setSystemTime(new Date('2025-01-01T12:30:00Z'));
    await user.click(screen.getByRole('button', { name: kmAdmin.common.refresh }));
    const notice = await screen.findByRole('alert');
    expect(notice.textContent).toContain(kmAdmin.common.staleData('2025-01-01 19:00'));
    screen.getByText(ORDER.order_number);

    await user.click(within(notice).getByRole('button', { name: km.common.tryAgain }));
    await screen.findByText(COMPLETED.order_number);
    screen.getByText(kmAdmin.common.loadedAt('2025-01-01 19:30'));
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.queryByText(ORDER.order_number)).toBeNull();
  });

  it('hides the list from an account that has lost its access', async () => {
    const { user } = openAdmin('/admin/orders', { 'GET /orders': [orderList([ORDER]), fail(403, 'FORBIDDEN')] });
    await user.click(await screen.findByRole('button', { name: kmAdmin.common.refresh }));

    expect((await screen.findByRole('alert')).textContent).toBe(km.errors.FORBIDDEN);
    expect(screen.queryByText(ORDER.order_number)).toBeNull();
    expect(screen.queryByRole('button', { name: km.common.tryAgain })).toBeNull();
  });
});
