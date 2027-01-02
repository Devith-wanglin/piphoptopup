import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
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
const ROUTING_NOT_AVAILABLE = ok({
  data: {
    enabled: true,
    order: null,
    eligibility: { eligible: false, code: null, reasons: [], message: null },
    active_decision: null,
    candidates: [],
  },
});

const openOrder = async (answers) => {
  const page = openAdmin('/admin/orders/7', {
    'GET /orders/7/routing-candidates': [ROUTING_NOT_AVAILABLE],
    ...answers,
  });
  await screen.findByRole('heading', { name: 'TKH-20250101-0007' });

  return page;
};

const expectNoDecision = () => {
  const names = [kmAdmin.review.markCompleted, kmAdmin.review.markFailed, kmAdmin.mismatch.settle];

  names.forEach((name) => expect(screen.queryByRole('button', { name })).toBeNull());
};

describe('order', () => {
  it('shows the order, its profit and its payments', async () => {
    await openOrder({ 'GET /orders/7': [COMPLETED] });

    expect(screen.getByText(kmAdmin.common.profit).nextSibling.textContent).toBe('$0.19');
    expect(screen.getByText(kmAdmin.common.cost).nextSibling.textContent).toBe('$0.80');
    expect(screen.getByText(km.fields.userId).nextSibling.textContent).toBe('123456789');
    const [, payment] = within(screen.getByRole('table', { name: kmAdmin.order.payments })).getAllByRole('row');
    within(payment).getByText(kmAdmin.codes.late_payment);
    within(payment).getByText('4000.00 KHR');
    within(payment).getByText('2025-01-01 19:40');
    expect(screen.getByText(kmAdmin.order.completedAt).nextSibling.textContent).toBe('2025-01-01 20:00');
    expect(screen.queryByText(kmAdmin.order.paidAt)).toBeNull();
    within(payment).getByText(/"transaction_hash": "abc123"/);
    expectNoDecision();
  });

  it.each(['manual_review', 'failed', 'completed'])('reminds the admin what to check before a refund of a %s order', async (status) => {
    await openOrder({ 'GET /orders/7': [ok({ data: { ...REVIEW.data.data, status } })] });

    const reminder = screen.getByRole('note');
    within(reminder).getByText('ចំណាំសម្រាប់ Admin មុនវេរប្រាក់សងអតិថិជន៖');
    expect(within(reminder).getAllByRole('listitem').map((step) => step.textContent)).toEqual([
      expect.stringMatching(/មិនជោគជ័យ \(failed\).*ការពារសងជាន់គ្នា/),
      expect.stringContaining('Piphoptopup alert'),
      expect.stringContaining('ហាមសងប្រាក់'),
      expect.stringContaining('ស្ថានភាព Order ភ្លាមក្រោយសងរួច'),
    ]);
  });

  it('completes an order in manual review', async () => {
    const { user, requestsTo } = await openOrder({
      'GET /orders/7': [REVIEW, COMPLETED],
      'PATCH /orders/7/status': [CHANGED],
    });
    screen.getByText(kmAdmin.review.reasons.late_payment);
    screen.getByText(kmAdmin.order.profitIfCompleted);

    await user.click(screen.getByRole('button', { name: kmAdmin.review.markCompleted }));
    const dialog = screen.getByRole('dialog', { name: kmAdmin.review.completedTitle });
    within(dialog).getByText(kmAdmin.review.noUndo);
    within(dialog).getByText('TKH-20250101-0007៖ 56 Diamonds សម្រាប់ ProGamerKH - 123456789 (1234)');
    expect(requestsTo('PATCH /orders/7/status')).toHaveLength(0);

    await user.type(within(dialog).getByLabelText(kmAdmin.review.note), 'Sent through the portal ');
    await user.click(within(dialog).getByRole('button', { name: kmAdmin.review.confirmCompleted }));

    await screen.findByText('បានរក្សាទុកហើយ។ ស្ថានភាពឥឡូវនេះ៖ ជោគជ័យ');
    await screen.findByText(kmAdmin.common.profit);
    expect(requestsTo('PATCH /orders/7/status').map(({ body }) => body)).toEqual([
      { status: 'completed', note: 'Sent through the portal' },
    ]);
    expect(screen.queryByRole('dialog')).toBeNull();
    expectNoDecision();
  });

  it('needs a note for an order that the supplier may have delivered', async () => {
    const { user, requestsTo } = await openOrder({
      'GET /orders/7': [ok({ data: { ...REVIEW.data.data, failure_reason: 'delivery_unclear' } }), COMPLETED],
      'PATCH /orders/7/status': [CHANGED],
    });
    await user.click(screen.getByRole('button', { name: kmAdmin.review.markCompleted }));
    const confirm = screen.getByRole('button', { name: kmAdmin.review.confirmCompleted });
    const note = screen.getByLabelText(kmAdmin.review.noteUnclear);

    expect(note.required).toBe(true);
    expect(confirm.disabled).toBe(true);
    await user.type(note, '   ');
    expect(confirm.disabled).toBe(true);
    await user.type(note, 'Topix has no such order');
    await user.click(confirm);

    await screen.findByText(kmAdmin.order.changed(kmAdmin.codes.completed));
    expect(requestsTo('PATCH /orders/7/status').map(({ body }) => body)).toEqual([
      { status: 'completed', note: 'Topix has no such order' },
    ]);
  });

  it('fails an order without a note, but not when the admin cancels', async () => {
    const { user, requestsTo } = await openOrder({
      'GET /orders/7': [REVIEW],
      'PATCH /orders/7/status': [CHANGED],
    });
    await user.click(screen.getByRole('button', { name: kmAdmin.review.markFailed }));
    await user.click(screen.getByRole('button', { name: kmAdmin.common.cancel }));
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(requestsTo('PATCH /orders/7/status')).toHaveLength(0);

    await user.click(screen.getByRole('button', { name: kmAdmin.review.markFailed }));
    await user.click(screen.getByRole('button', { name: kmAdmin.review.confirmFailed }));
    await screen.findByText(kmAdmin.order.changed(kmAdmin.codes.failed));
    expect(requestsTo('PATCH /orders/7/status')[0].body).toEqual({ status: 'failed', note: null });
  });

  it('sends one change for a double click', async () => {
    const { user, requestsTo } = await openOrder({
      'GET /orders/7': [REVIEW, COMPLETED],
      'PATCH /orders/7/status': [CHANGED],
    });
    await user.click(screen.getByRole('button', { name: kmAdmin.review.markCompleted }));
    await user.dblClick(screen.getByRole('button', { name: kmAdmin.review.confirmCompleted }));

    await screen.findByText(kmAdmin.order.changed(kmAdmin.codes.completed));
    expect(requestsTo('PATCH /orders/7/status')).toHaveLength(1);
  });

  it('says so when someone else has settled the order', async () => {
    const { user } = await openOrder({
      'GET /orders/7': [REVIEW],
      'PATCH /orders/7/status': [fail(422, 'VALIDATION_FAILED')],
    });
    await user.click(screen.getByRole('button', { name: kmAdmin.review.markFailed }));
    await user.click(screen.getByRole('button', { name: kmAdmin.review.confirmFailed }));

    await within(screen.getByRole('dialog')).findByText(kmAdmin.review.errors.VALIDATION_FAILED);
    expect(screen.queryByText(kmAdmin.order.changed(kmAdmin.codes.failed))).toBeNull();
  });

  // The supplier may have delivered it already, so the usual advice could deliver or refund it a second time.
  it.each([
    ['top-up', 'mlbb', 'api_direct', kmAdmin.review.byHandUnclear, kmAdmin.review.byHand],
    ['Robux', 'roblox', 'api_direct', kmAdmin.review.byHandUnclear, kmAdmin.review.byHand],
    ['gift card', 'roblox', 'pin_stock', kmAdmin.review.withPinUnclear, kmAdmin.review.withPin],
  ])('sends the admin to the supplier first when the delivery of a %s is unclear', async (_, game, deliveryType, advice, usual) => {
    const order = { ...ORDER, game, delivery_type: deliveryType, failure_reason: 'delivery_unclear', transactions: [] };
    await openOrder({ 'GET /orders/7': [ok({ data: order })] });

    screen.getByText(kmAdmin.review.reasons.delivery_unclear);
    screen.getByText(advice);
    expect(screen.queryByText(usual)).toBeNull();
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
      const button = screen.getByRole('button', { name: kmAdmin.mismatch.settle });
      expect(button.disabled).toBe(true);

      await user.type(screen.getByLabelText(kmAdmin.mismatch.note), ' Sent 4000 riel back ');
      await user.dblClick(button);

      await screen.findByText(kmAdmin.mismatch.settled);
      await screen.findByText(kmAdmin.mismatch.settledTitle);
      expect(requestsTo('PATCH /orders/7/payment-mismatch').map(({ body }) => body)).toEqual([
        { note: 'Sent 4000 riel back' },
      ]);
      expect(screen.queryByLabelText(kmAdmin.mismatch.note)).toBeNull();
    });

    it('keeps the note when it cannot be saved', async () => {
      const { user } = await openOrder({
        'GET /orders/7': [ok({ data: PROBLEM })],
        'PATCH /orders/7/payment-mismatch': [fail(422, 'VALIDATION_FAILED')],
      });
      await user.type(screen.getByLabelText(kmAdmin.mismatch.note), 'Refunded');
      await user.click(screen.getByRole('button', { name: kmAdmin.mismatch.settle }));

      await screen.findByText(kmAdmin.mismatch.alreadySettled);
      expect(screen.getByLabelText(kmAdmin.mismatch.note).value).toBe('Refunded');
    });

    it('is not shown for an order without one', async () => {
      await openOrder({ 'GET /orders/7': [COMPLETED] });

      expect(document.body.textContent).not.toContain(kmAdmin.mismatch.label);
      expect(screen.queryByText(kmAdmin.mismatch.title)).toBeNull();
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

    expect(screen.getByText('PIN').nextSibling.textContent).toBe('****5678 (បានប្រើ)');
    expect(screen.getByText(kmAdmin.order.supplierReference).nextSibling.textContent).toBe('PIN-12');
    expect(screen.getByText(kmAdmin.order.age).nextSibling.textContent).toBe(kmAdmin.order.ageConfirmed);
    const [, failed, success] = within(screen.getByRole('table', { name: kmAdmin.order.attempts })).getAllByRole('row');
    within(failed).getByText(/OUT_OF_STOCK/);
    within(success).getByText('$10.00');
  });

  it('names the company where the owner finds the order', async () => {
    await openOrder({ 'GET /orders/7': [ok({ data: { ...ORDER, fulfillment_supplier: 'gamecore', fulfillment_ref: '42', transactions: [] } })] });

    screen.getByText('Nexus');
  });

  it('shows our own reference when the supplier has not given one', async () => {
    const order = { ...ORDER, failure_reason: 'delivery_unclear', fulfillment_ref: null, transactions: [] };
    await openOrder({ 'GET /orders/7': [ok({ data: { ...order, fulfillment_request_ref: 'TOPUKH-1-a' } })] });

    expect(screen.getByText(kmAdmin.order.supplierReference).nextSibling.textContent).toBe('TOPUKH-1-a');
  });

  it('asks the admin to send the code of a card from Topix, because our stock has none', async () => {
    const order = {
      ...ORDER,
      game: 'roblox',
      delivery_type: 'pin_stock',
      primary_sku: 'RBX-PIN-1000 Robux',
      failure_reason: 'delivery_unclear',
      transactions: [],
    };
    const { user } = await openOrder({ 'GET /orders/7': [ok({ data: order })] });
    screen.getByText(kmAdmin.review.withSupplierPin);

    await user.click(screen.getByRole('button', { name: kmAdmin.review.markCompleted }));
    expect(screen.getByRole('dialog').textContent).toContain(kmAdmin.review.completedCheck);
  });

  it('asks for codes before a Roblox order without a PIN can be completed', async () => {
    const order = { ...ORDER, game: 'roblox', delivery_type: 'pin_stock', failure_reason: 'out_of_stock', transactions: [] };
    const { user } = await openOrder({
      'GET /orders/7': [ok({ data: order })],
      'PATCH /orders/7/status': [fail(422, 'PIN_OUT_OF_STOCK')],
    });
    screen.getByText(kmAdmin.review.reasons.out_of_stock);

    await user.click(screen.getByRole('button', { name: kmAdmin.review.markCompleted }));
    expect(screen.getByRole('dialog').textContent).toContain(kmAdmin.review.pinCheck);
    await user.click(screen.getByRole('button', { name: kmAdmin.review.confirmCompleted }));

    await screen.findByText(kmAdmin.review.errors.PIN_OUT_OF_STOCK);
  });
});
