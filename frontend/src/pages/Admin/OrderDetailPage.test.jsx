import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import { ORDER } from '../../testing/adminData';
import { fail, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const PAYMENT = {
  id: 3,
  gateway: 'bakong',
  external_ref: 'TKH-20250101-0007',
  md5_hash: 'd41d8cd98f00b204e9800998ecf8427e',
  amount: '4000.00',
  currency: 'KHR',
  status: 'late_payment',
  raw_payload: { transaction_hash: 'abc123' },
  created_at: '2025-01-01T12:40:00Z',
};
const REVIEW = ok({ data: { ...ORDER, failure_reason: 'late_payment', transactions: [PAYMENT] } });
const COMPLETED = ok({
  data: { ...ORDER, status: 'completed', completed_at: '2025-01-01T13:00:00Z', transactions: [PAYMENT] },
});
const CHANGED = ok({ data: { order_number: ORDER.order_number, status: 'completed', updated_at: '2025-01-01T13:00:00Z' } });

const openOrder = async (answers) => {
  const page = openAdmin('/admin/orders/7', answers);
  await screen.findByRole('heading', { name: 'TKH-20250101-0007' });

  return page;
};

describe('order', () => {
  it('shows the order, its profit and its payments', async () => {
    await openOrder({ 'GET /orders/7': [COMPLETED] });

    expect(screen.getByText('Profit').nextSibling.textContent).toBe('$0.19');
    expect(screen.getByText('Cost').nextSibling.textContent).toBe('$0.80');
    expect(screen.getByText('User ID').nextSibling.textContent).toBe('123456789');
    const [, payment] = within(screen.getByRole('table', { name: 'Payments' })).getAllByRole('row');
    within(payment).getByText('Late payment');
    within(payment).getByText('4000.00 KHR');
    within(payment).getByText('2025-01-01 19:40');
    expect(screen.getByText('Completed (KH time)').nextSibling.textContent).toBe('2025-01-01 20:00');
    expect(screen.queryByText('Paid (KH time)')).toBeNull();
    within(payment).getByText(/"transaction_hash": "abc123"/);
    expect(screen.queryByRole('button', { name: /^Mark/ })).toBeNull();
  });

  it('completes an order in manual review', async () => {
    const { user, requestsTo } = await openOrder({
      'GET /orders/7': [REVIEW, COMPLETED],
      'PATCH /orders/7/status': [CHANGED],
    });
    screen.getByText('The customer paid after the QR had expired.');
    screen.getByText('Profit if completed');

    await user.click(screen.getByRole('button', { name: 'Mark completed' }));
    const dialog = screen.getByRole('dialog', { name: 'Mark this order as completed?' });
    within(dialog).getByText('You cannot undo this.');
    expect(requestsTo('PATCH /orders/7/status')).toHaveLength(0);

    await user.type(within(dialog).getByLabelText('Note (optional)'), 'Sent through the portal ');
    await user.click(within(dialog).getByRole('button', { name: 'Yes, mark completed' }));

    await screen.findByText('The order is now completed.');
    await screen.findByText('Profit');
    expect(requestsTo('PATCH /orders/7/status').map(({ body }) => body)).toEqual([
      { status: 'completed', note: 'Sent through the portal' },
    ]);
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.queryByRole('button', { name: /^Mark/ })).toBeNull();
  });

  it('fails an order without a note, but not when the admin cancels', async () => {
    const { user, requestsTo } = await openOrder({
      'GET /orders/7': [REVIEW],
      'PATCH /orders/7/status': [CHANGED],
    });
    await user.click(screen.getByRole('button', { name: 'Mark failed' }));
    await user.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(requestsTo('PATCH /orders/7/status')).toHaveLength(0);

    await user.click(screen.getByRole('button', { name: 'Mark failed' }));
    await user.click(screen.getByRole('button', { name: 'Yes, mark failed' }));
    await screen.findByText('The order is now failed.');
    expect(requestsTo('PATCH /orders/7/status')[0].body).toEqual({ status: 'failed', note: null });
  });

  it('sends one change for a double click', async () => {
    const { user, requestsTo } = await openOrder({
      'GET /orders/7': [REVIEW, COMPLETED],
      'PATCH /orders/7/status': [CHANGED],
    });
    await user.click(screen.getByRole('button', { name: 'Mark completed' }));
    await user.dblClick(screen.getByRole('button', { name: 'Yes, mark completed' }));

    await screen.findByText('The order is now completed.');
    expect(requestsTo('PATCH /orders/7/status')).toHaveLength(1);
  });

  it('says so when someone else has settled the order', async () => {
    const { user } = await openOrder({
      'GET /orders/7': [REVIEW],
      'PATCH /orders/7/status': [fail(422, 'VALIDATION_FAILED')],
    });
    await user.click(screen.getByRole('button', { name: 'Mark failed' }));
    await user.click(screen.getByRole('button', { name: 'Yes, mark failed' }));

    await within(screen.getByRole('dialog')).findByText(/no longer in manual review/);
    expect(screen.queryByText('The order is now failed.')).toBeNull();
  });

  describe('payment problem', () => {
    const NOTE = '[2025-01-01 19:40] Received another payment of 4000.00 KHR (transaction abc).';
    const PROBLEM = { ...COMPLETED.data.data, payment_mismatch_flag: true, payment_mismatch_notes: NOTE };
    const SETTLED = { ...PROBLEM, payment_mismatch_flag: false, payment_mismatch_notes: `${NOTE}\nSettled` };

    it('is settled with a note, also for a completed order', async () => {
      const { user, requestsTo } = await openOrder({
        'GET /orders/7': [ok({ data: PROBLEM }), ok({ data: SETTLED })],
        'PATCH /orders/7/payment-mismatch': [ok({ data: {} })],
      });
      screen.getByText(NOTE);
      const button = screen.getByRole('button', { name: 'Mark payment problem as settled' });
      expect(button.disabled).toBe(true);

      await user.type(screen.getByLabelText('What did you do?'), ' Sent 4000 riel back ');
      await user.dblClick(button);

      await screen.findByText('The payment problem is settled.');
      await screen.findByText('Payment problem (settled)');
      expect(requestsTo('PATCH /orders/7/payment-mismatch').map(({ body }) => body)).toEqual([
        { note: 'Sent 4000 riel back' },
      ]);
      expect(screen.queryByLabelText('What did you do?')).toBeNull();
    });

    it('keeps the note when it cannot be saved', async () => {
      const { user } = await openOrder({
        'GET /orders/7': [ok({ data: PROBLEM })],
        'PATCH /orders/7/payment-mismatch': [fail(422, 'VALIDATION_FAILED')],
      });
      await user.type(screen.getByLabelText('What did you do?'), 'Refunded');
      await user.click(screen.getByRole('button', { name: 'Mark payment problem as settled' }));

      await screen.findByText('Someone has already settled this. Refresh the order.');
      expect(screen.getByLabelText('What did you do?').value).toBe('Refunded');
    });

    it('is not shown for an order without one', async () => {
      await openOrder({ 'GET /orders/7': [COMPLETED] });

      expect(screen.queryByText(/payment problem/i)).toBeNull();
    });
  });

  it('reports an unknown order', async () => {
    openAdmin('/admin/orders/999', { 'GET /orders/999': [fail(404, 'ORDER_NOT_FOUND')] });

    await screen.findByText(km.errors.ORDER_NOT_FOUND);
  });

  it('shows how a Roblox order was delivered, with a masked PIN', async () => {
    const delivered = {
      ...ORDER,
      game: 'roblox',
      status: 'completed',
      age_verified: true,
      fulfillment_method: 'pin_stock',
      fulfillment_supplier: 'stock',
      fulfillment_ref: 'PIN-12',
      pin: { id: 12, masked_code: '****5678', status: 'used' },
      fulfillment_attempts: [
        { id: 1, method: 'pin_stock', status: 'failed', error_message: 'OUT_OF_STOCK: there is no $10 PIN.', cost_usd: null, supplier_ref: null, created_at: '2025-01-01T12:01:00Z' },
        { id: 2, method: 'pin_stock', status: 'success', error_message: null, cost_usd: '10.00', supplier_ref: 'PIN-12', created_at: '2025-01-01T12:05:00Z' },
      ],
      transactions: [],
    };
    await openOrder({ 'GET /orders/7': [ok({ data: delivered })] });

    expect(screen.getByText('PIN').nextSibling.textContent).toBe('****5678 (used)');
    expect(screen.getByText('Supplier reference').nextSibling.textContent).toBe('PIN-12');
    expect(screen.getByText('Age 16+ confirmed').nextSibling.textContent).toBe('Yes');
    const [, failed, success] = within(screen.getByRole('table', { name: 'Delivery attempts' })).getAllByRole('row');
    within(failed).getByText(/OUT_OF_STOCK/);
    within(success).getByText('$10.00');
  });

  it('asks for codes before a Roblox order without a PIN can be completed', async () => {
    const { user } = await openOrder({
      'GET /orders/7': [ok({ data: { ...ORDER, game: 'roblox', failure_reason: 'out_of_stock', transactions: [] } })],
      'PATCH /orders/7/status': [fail(422, 'PIN_OUT_OF_STOCK')],
    });
    screen.getByText('The customer paid, but there was no PIN left.');

    await user.click(screen.getByRole('button', { name: 'Mark completed' }));
    screen.getByText(/sees it on the order page/);
    await user.click(screen.getByRole('button', { name: 'Yes, mark completed' }));

    await screen.findByText(/Add codes on the Roblox PINs page first/);
  });
});
