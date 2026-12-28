import { screen, waitFor, within } from '@testing-library/react';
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

    const { commerce, inventory, finance, orders, packages, reports, stock, stockHistory, suppliers } = kmAdmin.nav;
    const links = (group) => within(within(menu).getByRole('list', { name: group })).getAllByRole('link');
    expect([commerce, inventory, finance].map((group) => links(group).map((link) => link.textContent))).toEqual([
      [orders, packages],
      [stock, stockHistory, 'Roblox PIN', suppliers],
      [reports],
    ]);
    expect(within(menu).getByRole('link', { current: 'page' }).textContent).toBe(orders);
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
