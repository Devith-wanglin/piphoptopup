import { screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, OFFLINE, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const TEXTS = kmAdmin.actionCenter;
const SUMMARY = ok({
  data: {
    active: 5,
    open: 3,
    acknowledged: 2,
    by_severity: { CRITICAL: 1, HIGH: 2, MEDIUM: 1, LOW: 1 },
    by_item_type: { alert: 3, order: 2 },
    by_type: { out_of_stock: 1, order_manual_review: 1 },
  },
});
const list = (rows, meta = {}) =>
  ok({ data: rows, meta: { current_page: 1, per_page: 20, total: rows.length, last_page: 1, ...meta } });

const ALERT_ISSUE = {
  id: 'alert-12',
  item_type: 'alert',
  type: 'out_of_stock',
  severity: 'CRITICAL',
  status: 'OPEN',
  title: 'អស់ពីស្តុក',
  description: 'ទំនិញនេះអស់ពីស្តុក។',
  next_step: 'សូមពិនិត្យស្តុក រួចរង់ចាំឱ្យស្តុកមកវិញ។',
  detected_at: '2026-12-28T12:00:00Z',
  age_minutes: 32,
  supplier: 'limblox',
  package: { id: 40, name: '100 Robux', game: 'roblox', primary_sku: 'robux_viaid:100' },
  supplier_product: { id: 3, product_code: 'instant_transfer', is_shared_pool: true },
  order: null,
  context: { supplier: 'limblox', product_code: 'instant_transfer', status: 'OUT_OF_STOCK', quantity: 0, is_shared_pool: true },
  acknowledged_at: null,
  acknowledged_by: null,
  resolved_at: null,
  resolved_by: null,
  resolution_note: null,
  notes_count: 1,
};

const ORDER_ISSUE = {
  ...ALERT_ISSUE,
  id: 'order-7',
  item_type: 'order',
  type: 'order_manual_review',
  severity: 'HIGH',
  status: 'ACKNOWLEDGED',
  title: 'ការបញ្ជាទិញត្រូវការពិនិត្យដោយដៃ',
  description: 'ការបញ្ជាទិញនេះត្រូវការការពិនិត្យពីអ្នក។',
  next_step: 'សូមបើកការបញ្ជាទិញ រួចកំណត់ថាជោគជ័យ ឬបរាជ័យ។',
  age_minutes: 125,
  supplier: 'topix',
  package: { id: 3, name: '56 Diamonds', game: 'mlbb', primary_sku: 'MLBB-DIA-56' },
  supplier_product: null,
  order: { id: 7, order_number: 'TKH-20250101-0007', status: 'manual_review' },
  context: { order_number: 'TKH-20250101-0007', order_status: 'manual_review', failure_reason: 'supplier_failed', payment_mismatch_flag: true, fulfillment_supplier: 'topix' },
  acknowledged_at: '2026-12-28T12:10:00Z',
  acknowledged_by: 'Admin',
};

const ALERT_TIMELINE = [
  { id: 'a1', kind: 'opened', actor: 'ប្រព័ន្ធ', body: null, created_at: '2026-12-28T12:00:00Z' },
  { id: 'n1', kind: 'note', actor: 'Admin', body: 'កំណត់ចំណាំដំបូង', created_at: '2026-12-28T12:05:00Z' },
  { id: 'a2', kind: 'acknowledged', actor: 'Admin', body: null, created_at: '2026-12-28T12:10:00Z' },
];
const ALERT_DETAIL = { ...ALERT_ISSUE, timeline: ALERT_TIMELINE };
const ORDER_DETAIL = { ...ORDER_ISSUE, timeline: [{ id: 'a1', kind: 'opened', actor: 'ប្រព័ន្ធ', body: null, created_at: '2026-12-28T12:00:00Z' }] };

const open = (answers = {}, path = '/admin/action-center') =>
  openAdmin(path, {
    'GET /action-center/summary': [SUMMARY],
    'GET /action-center/issues': [list([ALERT_ISSUE, ORDER_ISSUE])],
    ...answers,
  });

const tile = (label) => screen.getByText(label, { selector: 'dt' }).nextSibling.textContent;

const openDetail = async (user, issue = ALERT_ISSUE) => {
  await user.click(await screen.findByRole('button', { name: `${TEXTS.view} ${issue.title}` }));

  return screen.findByRole('dialog', { name: TEXTS.detailTitle });
};

describe('action center page', () => {
  it('shows the summary and the issues with type, age and status', async () => {
    open();
    await screen.findByRole('table', { name: kmAdmin.nav.actionCenter });

    expect([
      tile(TEXTS.summary.active),
      tile(TEXTS.summary.open),
      tile(TEXTS.severities.CRITICAL),
      tile(TEXTS.severities.HIGH),
      tile(TEXTS.severities.MEDIUM),
      tile(TEXTS.severities.LOW),
    ]).toEqual(['5', '3', '1', '2', '1', '1']);

    const rows = screen.getAllByRole('row');
    expect(rows).toHaveLength(3);
    const alertRow = rows[1];
    within(alertRow).getByText(TEXTS.severities.CRITICAL);
    within(alertRow).getByText(TEXTS.itemTypes.alert);
    expect(within(alertRow).getAllByText(ALERT_ISSUE.title).length).toBeGreaterThan(0);
    within(alertRow).getByText(ALERT_ISSUE.description);
    within(alertRow).getByText('LimbLox');
    within(alertRow).getByText('100 Robux');
    within(alertRow).getByText(TEXTS.age.minutes(32));
    within(alertRow).getByText(TEXTS.statuses.OPEN);

    const orderRow = rows[2];
    within(orderRow).getByText(TEXTS.severities.HIGH);
    within(orderRow).getByText(TEXTS.itemTypes.order);
    expect(within(orderRow).getAllByText(ORDER_ISSUE.title).length).toBeGreaterThan(0);
    within(orderRow).getByText('Topix');
    within(orderRow).getByText('56 Diamonds');
    within(orderRow).getByText('TKH-20250101-0007');
    within(orderRow).getByText(TEXTS.age.hours(2));
    within(orderRow).getByText(TEXTS.statuses.ACKNOWLEDGED);
    expect(screen.getByRole('link', { current: 'page' }).textContent).toContain(kmAdmin.nav.actionCenter);
  });

  it('filters and paginates on the server and starts again at page one', async () => {
    const { user, requestsTo } = open({ 'GET /action-center/issues': [list([ALERT_ISSUE], { total: 45, last_page: 3 })] });
    await screen.findByText('ទំព័រទី 1 នៃ 3');
    const params = () => requestsTo('GET /action-center/issues').at(-1).params;
    expect(params()).toEqual({});

    await user.selectOptions(screen.getByLabelText(TEXTS.severity), TEXTS.severities.HIGH);
    await waitFor(() => expect(params()).toEqual({ severity: 'HIGH' }));
    await user.selectOptions(screen.getByLabelText(TEXTS.itemType), TEXTS.itemTypes.order);
    await waitFor(() => expect(params()).toEqual({ severity: 'HIGH', item_type: 'order' }));
    await user.selectOptions(screen.getByLabelText(kmAdmin.common.status), TEXTS.statuses.OPEN);
    await waitFor(() => expect(params()).toEqual({ severity: 'HIGH', item_type: 'order', status: 'OPEN' }));
    await user.type(screen.getByLabelText(TEXTS.search), 'TKH-20250101-0007 {Enter}');
    await waitFor(() => expect(params()).toEqual({ severity: 'HIGH', item_type: 'order', status: 'OPEN', q: 'TKH-20250101-0007' }));

    await user.click(screen.getByRole('button', { name: kmAdmin.common.nextPage }));
    await waitFor(() =>
      expect(params()).toEqual({ severity: 'HIGH', item_type: 'order', status: 'OPEN', q: 'TKH-20250101-0007', page: '2' }),
    );
    expect(requestsTo('GET /action-center/summary').length).toBeGreaterThanOrEqual(2);
  });

  it('shows an empty state when no issue matches', async () => {
    open({ 'GET /action-center/issues': [list([])] });

    await screen.findByText(TEXTS.none);
  });

  it('keeps old rows when a refresh fails and offers a new try after an error', async () => {
    const { user } = open({ 'GET /action-center/issues': [list([ALERT_ISSUE]), OFFLINE, list([ORDER_ISSUE])] });
    await screen.findAllByText(ALERT_ISSUE.title);

    await user.click(screen.getByRole('button', { name: kmAdmin.common.refresh }));
    const notice = await screen.findByRole('alert');
    expect(notice.textContent).toContain(km.errors.NETWORK_ERROR);
    expect(screen.getAllByText(ALERT_ISSUE.title).length).toBeGreaterThan(0);

    await user.click(within(notice).getByRole('button', { name: km.common.tryAgain }));
    await screen.findAllByText(ORDER_ISSUE.title);
    await waitFor(() => expect(screen.queryAllByText(ALERT_ISSUE.title)).toHaveLength(0));
  });

  it('shows the error and retry when the list fails, and no data for an account without access', async () => {
    const { user } = open({ 'GET /action-center/issues': [fail(500, 'SERVER_ERROR'), list([ALERT_ISSUE])] });
    await user.click(await screen.findByRole('button', { name: km.common.tryAgain }));
    expect((await screen.findAllByText(ALERT_ISSUE.title)).length).toBeGreaterThan(0);

    const forbidden = [fail(403, 'FORBIDDEN')];
    open({ 'GET /action-center/summary': forbidden, 'GET /action-center/issues': [...forbidden] }, '/admin/action-center?severity=HIGH');

    await waitFor(() => expect(screen.getAllByText(km.errors.FORBIDDEN).length).toBeGreaterThanOrEqual(1));
    expect(screen.queryByRole('button', { name: km.common.tryAgain })).toBeNull();
  });
});

describe('action center detail', () => {
  it('shows the description, next step, related links, context, timeline and age', async () => {
    const { user, requestsTo } = open({ 'GET /action-center/issues/alert-12': [ok({ data: ALERT_DETAIL })] });
    const dialog = await openDetail(user);

    expect(requestsTo('GET /action-center/issues/alert-12')).toHaveLength(1);
    within(dialog).getByRole('heading', { name: ALERT_ISSUE.title });
    within(dialog).getByText(TEXTS.severities.CRITICAL);
    within(dialog).getByText(TEXTS.statuses.OPEN);
    within(dialog).getByText(ALERT_ISSUE.description);
    within(dialog).getByText(ALERT_ISSUE.next_step);
    const value = (label) => within(dialog).getByText(label, { selector: 'dt' }).nextSibling.textContent;
    expect(value(TEXTS.labels.detectedAt)).toBe('2026-12-28 19:00');
    expect(value(TEXTS.columns.age)).toBe(TEXTS.age.minutes(32));
    expect(value(kmAdmin.alerts.context.status)).toBe(kmAdmin.stock.statuses.OUT_OF_STOCK);
    expect(value(kmAdmin.alerts.context.quantity)).toBe('0 Robux');
    expect(value(kmAdmin.alerts.context.is_shared_pool)).toBe(kmAdmin.alerts.context.sharedPool);

    expect(within(dialog).getByRole('link', { name: 'LimbLox' }).getAttribute('href')).toBe('/admin/suppliers');
    expect(within(dialog).getByRole('link', { name: '100 Robux' }).getAttribute('href')).toBe('/admin/packages?game=roblox');
    expect(within(dialog).getByRole('link', { name: 'robux_viaid:100' }).getAttribute('href')).toBe('/admin/inventory?q=robux_viaid%3A100');
    expect(within(dialog).getByRole('link', { name: 'instant_transfer' }).getAttribute('href')).toBe('/admin/inventory?q=instant_transfer');

    const timeline = within(dialog).getByRole('list', { name: TEXTS.labels.timeline });
    expect(timeline.parentElement.className).toContain('max-h-[60vh]');
    expect(timeline.parentElement.className).toContain('overflow-y-auto');
    const entries = within(timeline).getAllByRole('listitem');
    expect(entries).toHaveLength(3);
    expect(entries[0].textContent).toContain(TEXTS.timelineKinds.opened);
    expect(entries[1].textContent).toContain(TEXTS.timelineKinds.note);
    expect(entries[1].textContent).toContain('កំណត់ចំណាំដំបូង');
    expect(entries[1].textContent).toContain('Admin');
    expect(entries[2].textContent).toContain(TEXTS.timelineKinds.acknowledged);

    await user.click(within(dialog).getByRole('button', { name: km.common.close }));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('shows the context and the order link of an order issue', async () => {
    const { user } = open({ 'GET /action-center/issues/order-7': [ok({ data: ORDER_DETAIL })] });
    const dialog = await openDetail(user, ORDER_ISSUE);

    const value = (label) => within(dialog).getByText(label, { selector: 'dt' }).nextSibling.textContent;
    expect(value(TEXTS.context.failure_reason)).toBe(kmAdmin.codes.supplier_failed);
    expect(value(TEXTS.context.payment_mismatch_flag)).toBe(TEXTS.context.booleanYes);
    expect(value(TEXTS.context.fulfillment_supplier)).toBe('Topix');
    expect(value(kmAdmin.alerts.context.order_status)).toBe(kmAdmin.codes.manual_review);
    expect(within(dialog).getByRole('link', { name: 'TKH-20250101-0007' }).getAttribute('href')).toBe('/admin/orders/7');
    expect(within(dialog).queryByRole('button', { name: TEXTS.acknowledge })).toBeNull();
  });

  it('opens manual supplier routing for an order issue only when asked', async () => {
    const routing = ok({
      data: {
        enabled: true,
        order: { id: 7, order_number: 'TKH-20250101-0007', status: 'manual_review', package_name: '56 Diamonds', primary_sku: 'MLBB-DIA-56', game: 'mlbb', amount_usd: '0.99', preferred_supplier: 'topix' },
        eligibility: { eligible: false, code: 'already_sent_or_bound', reasons: ['already_sent_or_bound'], message: null },
        active_decision: null,
        candidates: [],
      },
    });
    const { user, requestsTo } = open({
      'GET /action-center/issues/order-7': [ok({ data: ORDER_DETAIL })],
      'GET /orders/7/routing-candidates': [routing],
    });
    const dialog = await openDetail(user, ORDER_ISSUE);
    expect(requestsTo('GET /orders/7/routing-candidates')).toHaveLength(0);

    await user.click(within(dialog).getByRole('button', { name: kmAdmin.routing.open }));

    await within(dialog).findByText('ការបញ្ជាទិញនេះបានផ្ញើ ឬភ្ជាប់ទៅអ្នកផ្គត់ផ្គង់រួចហើយ។');
    expect(requestsTo('GET /orders/7/routing-candidates')).toHaveLength(1);
  });

  it('explains an error of the detail by its code and can try again', async () => {
    const { user } = open({
      'GET /action-center/issues/alert-12': [fail(404, 'ISSUE_NOT_FOUND'), ok({ data: ALERT_DETAIL })],
    });
    const dialog = await openDetail(user);

    await within(dialog).findByText(TEXTS.errors.ISSUE_NOT_FOUND);
    await user.click(within(dialog).getByRole('button', { name: km.common.tryAgain }));
    await within(dialog).findByText(ALERT_ISSUE.next_step);
  });

  it('adds an internal note and loads the issue and the list again', async () => {
    const added = {
      ...ALERT_DETAIL,
      notes_count: 2,
      timeline: [...ALERT_TIMELINE, { id: 'n2', kind: 'note', actor: 'Admin', body: 'ពិនិត្យរួចហើយ', created_at: '2026-12-28T12:20:00Z' }],
    };
    const { user, requestsTo } = open({
      'GET /action-center/issues/alert-12': [ok({ data: ALERT_DETAIL })],
      'POST /action-center/issues/alert-12/notes': [ok({ data: added }, 201)],
    });
    const dialog = await openDetail(user);
    const before = requestsTo('GET /action-center/issues').length;
    const add = within(dialog).getByRole('button', { name: TEXTS.labels.addNote });
    expect(add.disabled).toBe(true);

    await user.type(within(dialog).getByLabelText(TEXTS.labels.noteLabel), ' ពិនិត្យរួចហើយ ');
    expect(add.disabled).toBe(false);
    await user.click(add);

    await within(dialog).findByText(TEXTS.noteAdded);
    expect(requestsTo('POST /action-center/issues/alert-12/notes')[0].body).toEqual({ body: 'ពិនិត្យរួចហើយ' });
    within(dialog).getByText('ពិនិត្យរួចហើយ');
    expect(within(dialog).getByLabelText(TEXTS.labels.noteLabel).value).toBe('');
    await waitFor(() => expect(requestsTo('GET /action-center/issues').length).toBeGreaterThan(before));
  });

  it('acknowledges an open issue and loads the issue and the list again', async () => {
    const acknowledged = { ...ALERT_DETAIL, status: 'ACKNOWLEDGED', acknowledged_at: '2026-12-28T12:15:00Z', acknowledged_by: 'Admin' };
    const { user, requestsTo } = open({
      'GET /action-center/issues/alert-12': [ok({ data: ALERT_DETAIL })],
      'PATCH /action-center/issues/alert-12/acknowledge': [ok({ data: acknowledged })],
    });
    const dialog = await openDetail(user);
    const before = requestsTo('GET /action-center/issues').length;

    await user.click(within(dialog).getByRole('button', { name: TEXTS.acknowledge }));

    await within(dialog).findByText(TEXTS.acknowledged);
    expect(requestsTo('PATCH /action-center/issues/alert-12/acknowledge')).toHaveLength(1);
    expect(requestsTo('PATCH /action-center/issues/alert-12/acknowledge')[0].body).toBeUndefined();
    expect(within(dialog).queryByRole('button', { name: TEXTS.acknowledge })).toBeNull();
    within(dialog).getByText(TEXTS.statuses.ACKNOWLEDGED);
    expect(within(dialog).getAllByText('Admin').length).toBeGreaterThan(0);
    await waitFor(() => expect(requestsTo('GET /action-center/issues').length).toBeGreaterThan(before));
  });

  it('resolves an issue with a required note and leaves no action controls', async () => {
    const resolved = {
      ...ALERT_DETAIL,
      status: 'RESOLVED',
      resolved_at: '2026-12-28T12:30:00Z',
      resolved_by: 'Admin',
      resolution_note: 'ស្តុកមកវិញហើយ',
    };
    const { user, requestsTo } = open({
      'GET /action-center/issues/alert-12': [ok({ data: ALERT_DETAIL })],
      'PATCH /action-center/issues/alert-12/resolve': [ok({ data: resolved })],
    });
    const dialog = await openDetail(user);
    const before = requestsTo('GET /action-center/issues').length;
    const resolve = within(dialog).getByRole('button', { name: TEXTS.resolve });
    expect(resolve.disabled).toBe(true);

    await user.type(within(dialog).getByLabelText(TEXTS.resolveNote), ' ស្តុកមកវិញហើយ ');
    expect(resolve.disabled).toBe(false);
    await user.click(resolve);

    await within(dialog).findByText(TEXTS.resolved);
    expect(requestsTo('PATCH /action-center/issues/alert-12/resolve')[0].body).toEqual({ note: 'ស្តុកមកវិញហើយ' });
    within(dialog).getByText(TEXTS.statuses.RESOLVED);
    expect(within(dialog).getByText(kmAdmin.alerts.labels.resolutionNote, { selector: 'dt' }).nextSibling.textContent).toBe('ស្តុកមកវិញហើយ');
    expect(within(dialog).queryByRole('button', { name: TEXTS.acknowledge })).toBeNull();
    expect(within(dialog).queryByRole('button', { name: TEXTS.resolve })).toBeNull();
    expect(within(dialog).queryByLabelText(TEXTS.resolveNote)).toBeNull();
    expect(within(dialog).queryByLabelText(TEXTS.labels.noteLabel)).toBeNull();
    await waitFor(() => expect(requestsTo('GET /action-center/issues').length).toBeGreaterThan(before));
  });

  it('explains an error of an action by its code', async () => {
    const { user } = open({
      'GET /action-center/issues/alert-12': [ok({ data: ALERT_DETAIL })],
      'PATCH /action-center/issues/alert-12/resolve': [fail(409, 'ISSUE_STATE_INVALID')],
    });
    const dialog = await openDetail(user);

    await user.type(within(dialog).getByLabelText(TEXTS.resolveNote), 'ព្យាយាម');
    await user.click(within(dialog).getByRole('button', { name: TEXTS.resolve }));

    expect((await within(dialog).findByRole('alert')).textContent).toBe(TEXTS.errors.ISSUE_STATE_INVALID);
    expect(within(dialog).getByRole('button', { name: TEXTS.resolve }).disabled).toBe(false);
  });
});
