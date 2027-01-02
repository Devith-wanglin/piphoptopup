import { act, cleanup, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { orderList } from '../../testing/adminData';
import { fail, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const ANSWERS = {
  'GET /orders': [orderList([])],
  'GET /packages': [ok({ data: [], game: { id: 1, slug: 'mlbb', name: 'Mobile Legends: Bang Bang' } })],
};

afterEach(() => {
  vi.useRealTimers();
});

describe('admin menu', () => {
  it('lists every page in its group and marks the open one', async () => {
    openAdmin('/admin/orders', ANSWERS);
    const menu = await screen.findByRole('navigation', { name: kmAdmin.nav.label });

    const { overview, actionCenter, alerts, commerce, inventory, finance, orders, packages, reports, stock, stockHistory, suppliers } = kmAdmin.nav;
    const links = (group) => within(within(menu).getByRole('list', { name: group })).getAllByRole('link');
    expect([overview, commerce, inventory, finance].map((group) => links(group).map((link) => link.textContent))).toEqual([
      [actionCenter, alerts],
      [orders, packages],
      [stock, stockHistory, 'Roblox PIN', suppliers],
      [reports],
    ]);
    expect(within(menu).getByRole('link', { current: 'page' }).textContent).toBe(orders);
  });

  it('shows the number of open alerts on its link, and nothing at zero', async () => {
    const summary = (open) => ok({ data: { open, acknowledged: 1, critical_open: 0 } });
    const first = openAdmin('/admin/orders', { ...ANSWERS, 'GET /alerts/summary': [summary(4)] });
    const withBadge = await screen.findByRole('link', { name: `${kmAdmin.nav.alerts} ${kmAdmin.alerts.badge(4)}` });
    expect(withBadge.textContent).toBe(`${kmAdmin.nav.alerts}4`);
    expect(first.requestsTo('GET /alerts/summary').length).toBeGreaterThanOrEqual(1);
    cleanup();

    openAdmin('/admin/orders', { ...ANSWERS, 'GET /alerts/summary': [summary(0)] });
    const plain = await screen.findByRole('link', { name: kmAdmin.nav.alerts });
    await waitFor(() => expect(plain.textContent).toBe(kmAdmin.nav.alerts));
    expect(screen.queryByRole('link', { name: `${kmAdmin.nav.alerts} ${kmAdmin.alerts.badge(0)}` })).toBeNull();
  });

  it('warns on every page while the balance at a supplier is low', async () => {
    const summary = (lowBalances) => ok({ data: { open: 1, acknowledged: 0, critical_open: 0, low_balances: lowBalances } });
    openAdmin('/admin/orders', {
      ...ANSWERS,
      'GET /alerts/summary': [summary([{ code: 'topix', name: 'Topix', balance_usd: '4.12', low_balance_usd: '5.00' }])],
    });

    await screen.findByText(kmAdmin.balance.warning('Topix', '$4.12', '$5.00'));
    expect(screen.getByRole('link', { name: kmAdmin.balance.open }).getAttribute('href')).toBe('/admin/suppliers');
    cleanup();

    openAdmin('/admin/orders', { ...ANSWERS, 'GET /alerts/summary': [summary([])] });
    await screen.findByRole('link', { name: `${kmAdmin.nav.alerts} ${kmAdmin.alerts.badge(1)}` });
    expect(screen.queryByRole('link', { name: kmAdmin.balance.open })).toBeNull();
  });

  it('shows the number of actionable issues on Action Center, and nothing at zero', async () => {
    const summary = (active) =>
      ok({ data: { active, open: active, acknowledged: 0, by_severity: { CRITICAL: active, HIGH: 0, MEDIUM: 0, LOW: 0 }, by_item_type: { alert: active, order: 0 }, by_type: {} } });
    const first = openAdmin('/admin/orders', { ...ANSWERS, 'GET /action-center/summary': [summary(5)] });
    const withBadge = await screen.findByRole('link', { name: `${kmAdmin.nav.actionCenter} ${kmAdmin.actionCenter.badge(5)}` });
    expect(withBadge.textContent).toBe(`${kmAdmin.nav.actionCenter}5`);
    expect(first.requestsTo('GET /action-center/summary').length).toBeGreaterThanOrEqual(1);
    cleanup();

    openAdmin('/admin/orders', { ...ANSWERS, 'GET /action-center/summary': [summary(0)] });
    const plain = await screen.findByRole('link', { name: kmAdmin.nav.actionCenter });
    await waitFor(() => expect(plain.textContent).toBe(kmAdmin.nav.actionCenter));
    expect(screen.queryByRole('link', { name: `${kmAdmin.nav.actionCenter} ${kmAdmin.actionCenter.badge(0)}` })).toBeNull();
  });

  // One is in the sidebar and one in the header of small screens.
  it.each([
    ['a live number with its status', { is_live: true }, km.liveStock.low_stock, kmAdmin.stock.notLive],
    ['that a number is old', { is_live: false }, kmAdmin.stock.notLive, km.liveStock.low_stock],
  ])('shows for LimbLox %s', async (_, changes, shown, hidden) => {
    const stock = { available_robux: 4500, status: 'low_stock', updated_at: '2026-12-29T03:15:00Z', ...changes };
    const { requestsTo } = openAdmin('/admin/orders', { ...ANSWERS, 'GET /stock/roblox': [ok(stock)] });

    expect(await screen.findAllByText('4,500 Robux')).toHaveLength(2);
    expect(screen.getAllByText(shown)).toHaveLength(2);
    // 03:15 UTC in Cambodia.
    expect(screen.getAllByText(kmAdmin.stock.clock('10:15'))).toHaveLength(2);
    expect(screen.queryByText(hidden)).toBeNull();
    expect(requestsTo('GET /stock/roblox')).toHaveLength(1);
  });

  it('asks for the stock of LimbLox again every minute', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const stock = (robux, status) =>
      ok({ available_robux: robux, max_order_robux: robux, status, updated_at: '2026-12-29T03:15:00Z', is_live: true });
    const { requestsTo } = openAdmin('/admin/orders', {
      ...ANSWERS,
      'GET /stock/roblox': [stock(0, 'out_of_stock'), stock(24512, 'in_stock')],
    });
    expect(await screen.findAllByText(km.liveStock.out_of_stock)).toHaveLength(2);

    await act(() => vi.advanceTimersByTimeAsync(60_000));
    expect(screen.getAllByText('24,512 Robux')).toHaveLength(2);
    expect(screen.getAllByText(km.liveStock.in_stock)).toHaveLength(2);
    expect(requestsTo('GET /stock/roblox')).toHaveLength(2);
  });

  it('says that the stock of LimbLox is unknown when it cannot be loaded, and asks nothing without a session', async () => {
    openAdmin('/admin/orders', { ...ANSWERS, 'GET /stock/roblox': [fail(500, 'SERVER_ERROR')] });
    expect(await screen.findAllByText(kmAdmin.stock.notLive)).toHaveLength(2);
    cleanup();

    const { requestsTo } = openAdmin('/admin/orders', ANSWERS, { isLoggedIn: false });
    await screen.findByLabelText(kmAdmin.login.email);
    expect(requestsTo('GET /stock/roblox')).toHaveLength(0);
  });

  it('opens as a window on small screens, and closes when a page is chosen', async () => {
    const { user } = openAdmin('/admin/orders', ANSWERS);
    const button = await screen.findByRole('button', { name: kmAdmin.nav.open });
    await user.click(button);

    const dialog = screen.getByRole('dialog', { name: 'Piphoptopup Admin' });
    await user.click(within(dialog).getByRole('link', { name: kmAdmin.nav.packages }));

    await screen.findByRole('heading', { name: kmAdmin.nav.packages });
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('gives the focus back when Esc closes it', async () => {
    const { user } = openAdmin('/admin/orders', ANSWERS);
    const button = await screen.findByRole('button', { name: kmAdmin.nav.open });
    await user.click(button);
    // Not the button that logs out.
    expect(document.activeElement.textContent).toBe(km.common.close);
    await user.keyboard('{Escape}');

    await waitFor(() => expect(document.activeElement).toBe(button));
    expect(screen.queryByRole('dialog')).toBeNull();
  });
});
