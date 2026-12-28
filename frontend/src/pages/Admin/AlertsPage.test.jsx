import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const TEXTS = kmAdmin.alerts;
const TELEGRAM_ERROR = 'Telegram answered with status 500.';
const SUMMARY = ok({ data: { open: 3, acknowledged: 1, critical_open: 2 } });
const list = (rows, meta = {}) =>
  ok({ data: rows, meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1, ...meta } });

const DELIVERY = {
  status: 'DELIVERED',
  attempts: 1,
  next_attempt_at: null,
  last_attempt_at: '2026-12-28T12:00:01Z',
  delivered_at: '2026-12-28T12:00:02Z',
};

const STOCK_ALERT = {
  id: 12,
  type: 'out_of_stock',
  severity: 'CRITICAL',
  status: 'OPEN',
  supplier: 'limblox',
  package: { id: 40, name: '100 Robux', game: 'roblox', primary_sku: 'robux_viaid:100' },
  supplier_product: { id: 3, product_code: 'instant_transfer', is_shared_pool: true },
  order: null,
  context: { status: 'OUT_OF_STOCK', previous_status: 'IN_STOCK', reason: 'shared_pool', quantity: 0, is_shared_pool: true },
  detected_at: '2026-12-28T12:00:00Z',
  last_seen_at: '2026-12-28T12:05:00Z',
  acknowledged_at: null,
  acknowledged_by: null,
  resolved_at: null,
  resolved_by: null,
  resolution_note: null,
  delivery: DELIVERY,
};

const STUCK_ALERT = {
  ...STOCK_ALERT,
  id: 13,
  type: 'order_stuck',
  severity: 'HIGH',
  status: 'ACKNOWLEDGED',
  supplier: null,
  package: null,
  supplier_product: null,
  order: { id: 5, order_number: 'TKH-20250101-0007', status: 'processing' },
  context: { order_number: 'TKH-20250101-0007', order_status: 'processing', paid_at: '2026-12-28T11:30:00Z', age_minutes: 30, supplier: null },
  delivery: { ...DELIVERY, status: 'PENDING', attempts: 0, delivered_at: null, last_attempt_at: null },
};

const DETAIL = {
  ...STOCK_ALERT,
  deliveries: [
    {
      id: 1,
      channel: 'telegram',
      status: 'DELIVERED',
      attempts: 1,
      next_attempt_at: null,
      last_attempt_at: '2026-12-28T12:00:01Z',
      delivered_at: '2026-12-28T12:00:02Z',
      last_error: null,
      created_at: '2026-12-28T12:00:00Z',
    },
    {
      id: 2,
      channel: 'telegram',
      status: 'FAILED',
      attempts: 3,
      next_attempt_at: '2026-12-28T12:10:00Z',
      last_attempt_at: '2026-12-28T12:05:00Z',
      delivered_at: null,
      last_error: 'Telegram answered with status 500.',
      created_at: '2026-12-28T12:00:00Z',
    },
  ],
};

const open = (answers = {}, path = '/admin/alerts') =>
  openAdmin(path, {
    'GET /alerts/summary': [SUMMARY],
    'GET /alerts': [list([STOCK_ALERT, STUCK_ALERT])],
    ...answers,
  });

const tile = (label) => screen.getByText(label, { selector: 'dt' }).nextSibling.textContent;

const openDetail = async (user, alert = STOCK_ALERT) => {
  await user.click(
    await screen.findByRole('button', { name: `${TEXTS.view} ${TEXTS.types[alert.type]}` }),
  );

  return screen.findByRole('dialog', { name: TEXTS.detailTitle });
};

describe('alerts page', () => {
  it('shows the summary and the alerts with their state and Telegram delivery', async () => {
    open();
    await screen.findByRole('table', { name: kmAdmin.nav.alerts });

    expect([tile(TEXTS.summary.open), tile(TEXTS.summary.acknowledged), tile(TEXTS.summary.critical)]).toEqual(['3', '1', '2']);
    const [, stock, stuck] = screen.getAllByRole('row');

    within(stock).getByText(TEXTS.severities.CRITICAL);
    expect(within(stock).getAllByText(TEXTS.types.out_of_stock).length).toBeGreaterThan(0);
    within(stock).getByText('100 Robux');
    within(stock).getByText('LimbLox');
    within(stock).getByText('2026-12-28 19:00');
    within(stock).getByText(TEXTS.statuses.OPEN);
    within(stock).getByText(TEXTS.delivery.DELIVERED);

    within(stuck).getByText(TEXTS.severities.HIGH);
    expect(within(stuck).getAllByText(TEXTS.types.order_stuck).length).toBeGreaterThan(0);
    within(stuck).getByText('TKH-20250101-0007');
    within(stuck).getByText(TEXTS.statuses.ACKNOWLEDGED);
    within(stuck).getByText(TEXTS.delivery.PENDING);
    expect(within(stuck).getByText('-')).toBeTruthy();
    expect(screen.getByRole('link', { current: 'page' }).textContent).toContain(kmAdmin.nav.alerts);
  });

  it('filters and paginates on the server and starts again at page one', async () => {
    const { user, requestsTo } = open({
      'GET /alerts': [list([STOCK_ALERT], { total: 45, last_page: 3 })],
    });
    await screen.findByText('ទំព័រទី 1 នៃ 3');
    const params = () => requestsTo('GET /alerts').at(-1).params;
    expect(params()).toEqual({});

    await user.selectOptions(screen.getByLabelText(kmAdmin.common.status), TEXTS.statuses.OPEN);
    await waitFor(() => expect(params()).toEqual({ status: 'OPEN' }));
    await user.selectOptions(screen.getByLabelText(TEXTS.severity), TEXTS.severities.HIGH);
    await waitFor(() => expect(params()).toEqual({ status: 'OPEN', severity: 'HIGH' }));
    await user.selectOptions(screen.getByLabelText(kmAdmin.order.supplier), 'LimbLox');
    await waitFor(() => expect(params()).toEqual({ status: 'OPEN', severity: 'HIGH', supplier: 'limblox' }));
    await user.type(screen.getByLabelText(TEXTS.search), 'robux_viaid:100 {Enter}');
    await waitFor(() => expect(params()).toEqual({ status: 'OPEN', severity: 'HIGH', supplier: 'limblox', q: 'robux_viaid:100' }));
    fireEvent.change(screen.getByLabelText(kmAdmin.orders.from), { target: { value: '2026-12-01' } });
    await waitFor(() => expect(params()).toEqual({ status: 'OPEN', severity: 'HIGH', supplier: 'limblox', q: 'robux_viaid:100', from: '2026-12-01' }));
    fireEvent.change(screen.getByLabelText(kmAdmin.orders.to), { target: { value: '2026-12-28' } });
    await waitFor(() =>
      expect(params()).toEqual({
        status: 'OPEN',
        severity: 'HIGH',
        supplier: 'limblox',
        q: 'robux_viaid:100',
        from: '2026-12-01',
        to: '2026-12-28',
      }),
    );

    await user.click(screen.getByRole('button', { name: kmAdmin.common.nextPage }));
    await waitFor(() =>
      expect(params()).toEqual({
        status: 'OPEN',
        severity: 'HIGH',
        supplier: 'limblox',
        q: 'robux_viaid:100',
        from: '2026-12-01',
        to: '2026-12-28',
        page: '2',
      }),
    );
    // The summary belongs to the page and is loaded again with it.
    expect(requestsTo('GET /alerts/summary').length).toBeGreaterThanOrEqual(2);
  });

  it('shows an empty state when no alert matches', async () => {
    open({ 'GET /alerts': [list([])] });

    await screen.findByText(TEXTS.none);
  });

  it('keeps old rows when a refresh fails and offers a new try after an error', async () => {
    const { user } = open({ 'GET /alerts': [list([STOCK_ALERT]), OFFLINE, list([STUCK_ALERT])] });
    await screen.findAllByText(TEXTS.types.out_of_stock);

    await user.click(screen.getByRole('button', { name: kmAdmin.common.refresh }));
    const notice = await screen.findByRole('alert');
    expect(notice.textContent).toContain(km.errors.NETWORK_ERROR);
    expect(screen.getAllByText(TEXTS.types.out_of_stock).length).toBeGreaterThan(0);

    await user.click(within(notice).getByRole('button', { name: km.common.tryAgain }));
    await screen.findAllByText(TEXTS.types.order_stuck);
    await waitFor(() => expect(screen.queryAllByText(TEXTS.types.out_of_stock)).toHaveLength(0));
    expect(screen.getAllByText(TEXTS.types.order_stuck).length).toBeGreaterThan(0);
  });

  it('shows the error and retry when the list fails, and no data for an account without access', async () => {
    const { user } = open({ 'GET /alerts': [fail(500, 'SERVER_ERROR'), list([STOCK_ALERT])] });
    await user.click(await screen.findByRole('button', { name: km.common.tryAgain }));
    expect((await screen.findAllByText(TEXTS.types.out_of_stock)).length).toBeGreaterThan(0);

    const forbidden = [fail(403, 'FORBIDDEN')];
    open({ 'GET /alerts/summary': forbidden, 'GET /alerts': [...forbidden] }, '/admin/alerts?status=OPEN');

    await waitFor(() => expect(screen.getAllByText(km.errors.FORBIDDEN).length).toBeGreaterThanOrEqual(1));
    expect(screen.queryByRole('button', { name: km.common.tryAgain })).toBeNull();
  });
});

describe('alert detail', () => {
  it('shows context, related links and the Telegram deliveries', async () => {
    const { user, requestsTo } = open({ 'GET /alerts/12': [ok({ data: DETAIL })] });
    const dialog = await openDetail(user);

    expect(requestsTo('GET /alerts/12')).toHaveLength(1);
    within(dialog).getByRole('heading', { name: TEXTS.types.out_of_stock });
    within(dialog).getByText(TEXTS.severities.CRITICAL);
    const value = (label) => within(dialog).getByText(label, { selector: 'dt' }).nextSibling.textContent;
    expect(value(TEXTS.labels.lastSeenAt)).toBe('2026-12-28 19:05');
    expect(value(TEXTS.context.previous_status)).toBe(kmAdmin.stock.statuses.IN_STOCK);
    expect(value(TEXTS.context.reason)).toBe(TEXTS.context.poolReason);
    expect(value(TEXTS.context.quantity)).toBe('0 Robux');
    expect(value(TEXTS.context.is_shared_pool)).toBe(TEXTS.context.sharedPool);

    expect(within(dialog).getByRole('link', { name: 'LimbLox' }).getAttribute('href')).toBe('/admin/suppliers');
    expect(within(dialog).getByRole('link', { name: '100 Robux' }).getAttribute('href')).toBe('/admin/packages?game=roblox');
    expect(within(dialog).getByRole('link', { name: 'robux_viaid:100' }).getAttribute('href')).toBe('/admin/inventory?q=robux_viaid%3A100');
    expect(within(dialog).getByRole('link', { name: 'instant_transfer' }).getAttribute('href')).toBe('/admin/inventory?q=instant_transfer');

    const deliveries = within(dialog).getByRole('table', { name: TEXTS.labels.deliveries });
    const rows = within(deliveries).getAllByRole('row');
    expect(rows).toHaveLength(3);
    expect([...rows[1].cells].map((cell) => cell.textContent)).toEqual([
      `${TEXTS.delivery.DELIVERED}2026-12-28 19:00`,
      '1',
      '2026-12-28 19:00',
      '-',
      '2026-12-28 19:00',
      '-',
    ]);
    within(rows[2]).getByText(TEXTS.delivery.FAILED);
    expect(rows[2].cells[1].textContent).toBe('3');
    within(rows[2]).getByText(TELEGRAM_ERROR);

    await user.click(within(dialog).getByRole('button', { name: km.common.close }));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('links an order of a stuck order alert to that order', async () => {
    const { user } = open({
      'GET /alerts/13': [ok({ data: { ...STUCK_ALERT, deliveries: [] } })],
    });
    const dialog = await openDetail(user, STUCK_ALERT);

    expect(within(dialog).getByRole('link', { name: 'TKH-20250101-0007' }).getAttribute('href')).toBe('/admin/orders/5');
    within(dialog).getByText(TEXTS.labels.noDeliveries);
    within(dialog).getByText(kmAdmin.codes.processing);
    within(dialog).getByText(kmAdmin.stock.minutes(30));
  });

  it('acknowledges an open alert and loads the list and the summary again', async () => {
    const acknowledged = {
      ...DETAIL,
      status: 'ACKNOWLEDGED',
      acknowledged_at: '2026-12-28T12:10:00Z',
      acknowledged_by: 'Admin',
    };
    const { user, requestsTo } = open({
      'GET /alerts/12': [ok({ data: DETAIL })],
      'PATCH /alerts/12/acknowledge': [ok({ data: acknowledged })],
    });
    const dialog = await openDetail(user);
    const before = requestsTo('GET /alerts').length;

    await user.click(within(dialog).getByRole('button', { name: TEXTS.acknowledge }));

    await within(dialog).findByText(TEXTS.acknowledged);
    expect(requestsTo('PATCH /alerts/12/acknowledge')).toHaveLength(1);
    expect(requestsTo('PATCH /alerts/12/acknowledge')[0].body).toBeUndefined();
    expect(within(dialog).queryByRole('button', { name: TEXTS.acknowledge })).toBeNull();
    expect(within(dialog).getByText(TEXTS.statuses.ACKNOWLEDGED)).toBeTruthy();
    within(dialog).getByText('Admin');
    await waitFor(() => expect(requestsTo('GET /alerts').length).toBeGreaterThan(before));
    expect(requestsTo('GET /alerts/summary').length).toBeGreaterThanOrEqual(3);
  });

  it('needs a note to resolve an alert and sends it', async () => {
    const resolved = {
      ...STUCK_ALERT,
      status: 'RESOLVED',
      resolved_at: '2026-12-28T12:20:00Z',
      resolved_by: 'Admin',
      resolution_note: 'Checked with Topix',
      deliveries: [],
    };
    const { user, requestsTo } = open({
      'GET /alerts/13': [ok({ data: { ...STUCK_ALERT, deliveries: [] } })],
      'PATCH /alerts/13/resolve': [ok({ data: resolved })],
    });
    const dialog = await openDetail(user, STUCK_ALERT);
    const resolve = within(dialog).getByRole('button', { name: TEXTS.resolve });

    expect(resolve.disabled).toBe(true);
    await user.type(within(dialog).getByLabelText(TEXTS.resolveNote), '  Checked with Topix ');
    expect(resolve.disabled).toBe(false);
    await user.click(resolve);

    await within(dialog).findByText(TEXTS.resolved);
    expect(requestsTo('PATCH /alerts/13/resolve')[0].body).toEqual({ note: 'Checked with Topix' });
    expect(within(dialog).queryByLabelText(TEXTS.resolveNote)).toBeNull();
    expect(within(dialog).queryByRole('button', { name: TEXTS.acknowledge })).toBeNull();
    within(dialog).getByText('Checked with Topix');
    within(dialog).getByText(TEXTS.statuses.RESOLVED);
  });

  it('explains the errors of an action by their code and keeps the form', async () => {
    const { user } = open({
      'GET /alerts/12': [ok({ data: DETAIL })],
      'PATCH /alerts/12/acknowledge': [fail(409, 'ALERT_STATE_INVALID')],
      'PATCH /alerts/12/resolve': [fail(404, 'ALERT_NOT_FOUND')],
    });
    const dialog = await openDetail(user);

    await user.click(within(dialog).getByRole('button', { name: TEXTS.acknowledge }));
    expect((await within(dialog).findByRole('alert')).textContent).toBe(TEXTS.errors.ALERT_STATE_INVALID);
    within(dialog).getByRole('button', { name: TEXTS.acknowledge });

    await user.type(within(dialog).getByLabelText(TEXTS.resolveNote), 'Done');
    await user.click(within(dialog).getByRole('button', { name: TEXTS.resolve }));
    await waitFor(() => expect(within(dialog).getByRole('alert').textContent).toBe(TEXTS.errors.ALERT_NOT_FOUND));
    expect(within(dialog).getByLabelText(TEXTS.resolveNote).value).toBe('Done');
  });
});
