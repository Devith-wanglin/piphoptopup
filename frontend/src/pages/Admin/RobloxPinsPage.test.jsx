import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const USED = {
  id: 12,
  masked_code: '****5678',
  value_usd: '10.00',
  status: 'used',
  order_id: 7,
  order_number: 'TKH-20250101-0007',
  used_at: '2025-01-01T12:00:00Z',
  created_at: '2025-01-01T11:00:00Z',
};
const STOCK = [
  { value_usd: 5, available: 20, is_low: false },
  { value_usd: 10, available: 2, is_low: true },
];
const LIST = ok({ data: [USED], stock: STOCK, meta: { current_page: 1, per_page: 20, total: 41, last_page: 3 } });

const openPins = async (answers) => {
  const page = openAdmin('/admin/roblox/pins', { 'GET /roblox/pins': [LIST], ...answers });
  await screen.findByRole('table', { name: 'PIN' });

  return page;
};

const addCodes = async (user, value, codes) => {
  await user.selectOptions(screen.getByLabelText(kmAdmin.pins.value), value);
  await user.click(screen.getByLabelText(kmAdmin.pins.codes));
  await user.paste(codes);
  await user.click(screen.getByRole('button', { name: kmAdmin.pins.add }));
};

describe('Roblox PINs', () => {
  it('shows the stock, a warning and masked codes', async () => {
    await openPins();

    expect(screen.getByText('កាត $5 នៅសល់').nextSibling.textContent).toBe('20');
    expect(screen.getByRole('alert').textContent).toContain('ជិតអស់ស្តុក៖ $10 (នៅសល់ 2)');
    const [, pin] = screen.getAllByRole('row');
    within(pin).getByText('****5678');
    within(pin).getByText(kmAdmin.codes.used);
    expect(within(pin).getByRole('link', { name: 'TKH-20250101-0007' }).getAttribute('href')).toBe('/admin/orders/7');
  });

  it('needs no stock for a card in Robux, which has no value in USD', async () => {
    const list = ok({
      data: [{ ...USED, value_usd: null }],
      stock: [],
      meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
    });
    await openPins({ 'GET /roblox/pins': [list] });

    screen.getByText(kmAdmin.pins.noPackage);
    const [, pin] = screen.getAllByRole('row');
    within(pin).getByText('Robux');
  });

  it('adds one code per line and tells how many were new', async () => {
    const { user, requestsTo } = await openPins({
      'POST /roblox/pins': [ok({ data: { added: 2, skipped: 1 } }, 201)],
    });

    await addCodes(user, '10', 'AAAA-1111-2222\r\n\n  BBBB-1111-2222  \nAAAA-1111-2222\n');

    await screen.findByText('បានបន្ថែម PIN ចំនួន 2 សម្រាប់កាត $10។ រំលង 1 ព្រោះមានរួចហើយ។');
    await screen.findByRole('table', { name: 'PIN' });
    expect(requestsTo('POST /roblox/pins')[0].body).toEqual({
      value_usd: 10,
      codes: ['AAAA-1111-2222', 'BBBB-1111-2222', 'AAAA-1111-2222'],
    });
    expect(requestsTo('GET /roblox/pins')).toHaveLength(2);
    expect(screen.getByLabelText(kmAdmin.pins.codes).value).toBe('');
  });

  it('names the wrong lines and sends nothing', async () => {
    const { user, requestsTo } = await openPins();
    await user.click(screen.getByRole('button', { name: kmAdmin.pins.add }));
    screen.getByText(kmAdmin.pins.valueRule);
    screen.getByText(kmAdmin.pins.emptyRule);

    await addCodes(user, '5', 'AAAA-1111-2222\n\nshort\nwith a space');

    screen.getByText(kmAdmin.pins.linesRule('3, 4'));
    expect(requestsTo('POST /roblox/pins')).toHaveLength(0);
  });

  it('keeps the codes in the form when the server refuses them', async () => {
    const { user } = await openPins({
      'POST /roblox/pins': [fail(400, 'VALIDATION_FAILED', { details: { value_usd: ['The selected value is invalid.'] } })],
    });

    await addCodes(user, '5', 'AAAA-1111-2222');

    await screen.findByText(kmAdmin.pins.valueGone);
    expect(screen.queryByText('The selected value is invalid.')).toBeNull();
    expect(screen.getByLabelText(kmAdmin.pins.codes).value).toBe('AAAA-1111-2222');
  });

  it('filters by status and opens the next page', async () => {
    const { user, requestsTo } = await openPins();

    await user.selectOptions(screen.getByLabelText(kmAdmin.common.status), 'available');
    await user.click(screen.getByRole('button', { name: km.common.nextPage }));

    expect(requestsTo('GET /roblox/pins').map(({ params }) => params)).toEqual([
      { page: 1 },
      { page: 1, status: 'available' },
      { page: 2, status: 'available' },
    ]);
  });
});
