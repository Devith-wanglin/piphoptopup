import { cleanup, screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { orderList } from '../../testing/adminData';
import { ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const ANSWERS = {
  'GET /orders': [orderList([])],
  'GET /packages': [ok({ data: [], game: { id: 1, slug: 'mlbb', name: 'Mobile Legends: Bang Bang' } })],
};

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

  it('opens as a window on small screens, and closes when a page is chosen', async () => {
    const { user } = openAdmin('/admin/orders', ANSWERS);
    const button = await screen.findByRole('button', { name: kmAdmin.nav.open });
    await user.click(button);

    const dialog = screen.getByRole('dialog', { name: 'TopUpKH Admin' });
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
