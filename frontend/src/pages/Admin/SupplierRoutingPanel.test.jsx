import { screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { fail, ok } from '../../testing/fakeApi';
import { openAdmin } from '../../testing/openAdmin';

const { routing } = kmAdmin;
const TITLE = routing.title;
const ORDER = {
  id: 7,
  order_number: 'TKH-20250101-0007',
  status: 'manual_review',
  game: 'roblox',
  package_name: '100 Robux',
  delivery_type: 'api_direct',
  primary_sku: 'robux_viaid:100',
  player_id: '156',
  zone_id: null,
  player_name: 'Builder_KH',
  amount_usd: '0.83',
  amount_khr: 3320,
  cost_usd: '0.58',
  profit_usd: '0.25',
  supplier_ref: null,
  payment_mismatch_flag: false,
  failure_reason: 'out_of_stock',
  created_at: '2026-12-29T01:00:00Z',
  paid_at: '2026-12-29T01:01:00Z',
  completed_at: null,
  fulfillment_method: null,
  fulfillment_supplier: null,
  fulfillment_ref: null,
  fulfillment_request_ref: null,
  age_verified: true,
  pin: null,
  fulfillment_attempts: [],
  transactions: [],
};

const LIMBLOX = {
  mapping_id: 2,
  supplier: { code: 'limblox', name: 'Limblox' },
  supplier_sku: 'instant_transfer',
  region: null,
  is_preferred: false,
  eligible: true,
  ineligible_reasons: [],
  health: 'HEALTHY',
  availability: {
    status: 'IN_STOCK',
    quantity: 14500,
    max_per_order: 5000,
    observed_at: '2026-12-29T03:00:00Z',
    is_fresh: true,
    fresh_minutes: 5,
  },
  cost_usd: '0.58',
  currency: 'USD',
  expected_margin_usd: '0.25',
  delivery: { notice_code: '5_60_seconds', requires_customer_consent: false },
  mapping: { verified_at: '2026-12-28T03:00:00Z', pool_units: 100 },
};

const TOPIX = {
  mapping_id: 5,
  supplier: { code: 'topix', name: 'Topix' },
  supplier_sku: 'robux_viaid:100',
  region: null,
  is_preferred: false,
  eligible: true,
  ineligible_reasons: [],
  health: 'HEALTHY',
  availability: {
    status: 'UNKNOWN',
    quantity: null,
    max_per_order: null,
    observed_at: '2026-12-29T02:00:00Z',
    is_fresh: true,
    fresh_minutes: 90,
  },
  cost_usd: '0.62',
  currency: 'USD',
  expected_margin_usd: '0.21',
  delivery: { notice_code: 'up_to_7_days', requires_customer_consent: true },
  mapping: { verified_at: '2026-12-28T02:00:00Z', pool_units: null },
};

const preferred = (candidate) => ({
  ...candidate,
  is_preferred: true,
  eligible: false,
  ineligible_reasons: ['preferred_supplier'],
});

const routingAnswer = ({
  candidates = [preferred(TOPIX), LIMBLOX],
  activeDecision = null,
  eligibility = { eligible: true, code: null, reasons: [], message: null },
} = {}) =>
  ok({
    data: {
      enabled: true,
      order: {
        id: 7,
        order_number: ORDER.order_number,
        status: 'manual_review',
        package_name: '100 Robux',
        primary_sku: 'robux_viaid:100',
        game: 'roblox',
        amount_usd: '0.83',
        preferred_supplier: 'topix',
      },
      eligibility,
      active_decision: activeDecision,
      candidates,
    },
  });

const SUBMITTED = {
  id: 1,
  status: 'submitted',
  supplier: 'limblox',
  supplier_sku: 'instant_transfer',
  cost_usd: '0.58',
  currency: 'USD',
  expected_margin_usd: '0.25',
  customer_consent_note: null,
  approved_by: 'Owner',
  approved_at: '2026-12-29T04:00:00Z',
  outcome_code: 'pending',
  evidence: {},
};

const openOrder = async (answers = {}) => {
  const page = openAdmin('/admin/orders/7', {
    'GET /orders/7': [ok({ data: ORDER })],
    'GET /orders/7/routing-candidates': [routingAnswer()],
    ...answers,
  });
  await screen.findByRole('heading', { name: ORDER.order_number });

  const panel = await screen.findByRole('region', { name: TITLE });
  // The panel is there before its candidates, which come with a request of their own.
  await waitFor(() => expect(within(panel).queryByText(km.common.loading)).toBeNull());

  return { ...page, panel };
};

const confirmButton = (panel) => within(panel).getByRole('button', { name: `${routing.confirm.submit}` });

describe('manual supplier routing', () => {
  it('shows verified candidates side by side with health, freshness, cost, margin and delivery notice', async () => {
    const { panel } = await openOrder();
    const topix = within(panel).getByRole('article', { name: 'Topix' });
    const limblox = within(panel).getByRole('article', { name: 'Limblox' });

    expect(limblox.parentElement.className).toContain('md:grid-cols-2');
    within(topix).getByText(routing.preferred);
    within(topix).getByText(`${routing.health}: ${routing.healthValues.HEALTHY}`);
    within(topix).getByText(`$0.62 USD`);
    within(topix).getByText('$0.21');
    within(topix).getByText(routing.deliveryValues.up_to_7_days);
    within(topix).getByText(routing.consentNeeded);
    expect(within(topix).getByRole('button', { name: `${routing.preferred} Topix` }).disabled).toBe(true);

    within(limblox).getByText(`${routing.availabilityValues.IN_STOCK} — ${routing.quantity(14500)}`);
    within(limblox).getByText(`2026-12-29 10:00 — ${routing.fresh(5)}`);
    within(limblox).getByText(routing.deliveryValues['5_60_seconds']);
    expect(within(limblox).getByRole('button', { name: `${routing.choose} Limblox` }).disabled).toBe(false);
  });

  it('approves Limblox once after explicit confirmation and shows the decision', async () => {
    const { user, requestsTo, panel } = await openOrder({
      'GET /orders/7': [ok({ data: ORDER }), ok({ data: ORDER })],
      'GET /orders/7/routing-candidates': [routingAnswer(), routingAnswer({ activeDecision: SUBMITTED })],
      'POST /orders/7/routing-decisions': [ok({ data: SUBMITTED }, 201)],
    });

    await user.click(within(panel).getByRole('button', { name: `${routing.choose} Limblox` }));
    const dialog = screen.getByRole('dialog', { name: routing.confirm.title });
    within(dialog).getByText(routing.confirm.ownerNotice);
    within(dialog).getByText(routing.confirm.summary('Limblox', 'instant_transfer'));
    within(dialog).getByText(routing.confirm.irreversible);
    const submit = confirmButton(dialog);
    expect(submit.disabled).toBe(true);

    await user.click(within(dialog).getByLabelText(routing.confirm.checkbox));
    expect(submit.disabled).toBe(false);
    await user.dblClick(submit);

    await screen.findByText(routing.success('Limblox'));
    expect(requestsTo('POST /orders/7/routing-decisions')).toHaveLength(1);
    expect(requestsTo('POST /orders/7/routing-decisions')[0].body).toEqual({
      supplier: 'limblox',
      package_supplier_mapping_id: 2,
      confirmed: true,
    });
    expect(screen.queryByRole('dialog')).toBeNull();
    const refreshed = await screen.findByRole('region', { name: TITLE });
    await within(refreshed).findByText(routing.decisionStatuses.submitted);
    await within(refreshed).findByText(routing.outcome.pending);
    expect(within(refreshed).queryByRole('button', { name: `${routing.choose} Limblox` })).toBeNull();
    await waitFor(() => expect(requestsTo('GET /orders/7').length).toBeGreaterThanOrEqual(2));
  });

  it('requires a customer consent note to route Robux to Topix', async () => {
    const decision = {
      ...SUBMITTED,
      id: 2,
      supplier: 'topix',
      supplier_sku: 'robux_viaid:100',
      cost_usd: '0.62',
      expected_margin_usd: '0.21',
      customer_consent_note: 'Customer agreed to wait up to 7 days',
      outcome_code: 'accepted',
    };
    const { user, requestsTo, panel } = await openOrder({
      'GET /orders/7': [ok({ data: ORDER }), ok({ data: ORDER })],
      'GET /orders/7/routing-candidates': [
        routingAnswer({ candidates: [preferred(LIMBLOX), TOPIX] }),
        routingAnswer({ activeDecision: decision }),
      ],
      'POST /orders/7/routing-decisions': [ok({ data: decision }, 201)],
    });

    await user.click(within(panel).getByRole('button', { name: `${routing.choose} Topix` }));
    const dialog = screen.getByRole('dialog', { name: routing.confirm.title });
    within(dialog).getByText(routing.confirm.consentWarning);
    const submit = confirmButton(dialog);
    const checkbox = within(dialog).getByLabelText(routing.confirm.checkbox);
    const note = within(dialog).getByLabelText(routing.confirm.consentLabel);

    expect(submit.disabled).toBe(true);
    await user.click(checkbox);
    expect(submit.disabled).toBe(true);
    await user.type(note, '   ');
    expect(submit.disabled).toBe(true);
    await user.type(note, 'Customer agreed to wait up to 7 days');
    expect(submit.disabled).toBe(false);
    await user.click(submit);

    await screen.findByText(routing.success('Topix'));
    expect(requestsTo('POST /orders/7/routing-decisions')[0].body).toEqual({
      supplier: 'topix',
      package_supplier_mapping_id: 5,
      confirmed: true,
      customer_consent_note: 'Customer agreed to wait up to 7 days',
    });
    const refreshed = await screen.findByRole('region', { name: TITLE });
    await within(refreshed).findByText(routing.outcome.accepted);
    await within(refreshed).findByText('Customer agreed to wait up to 7 days');
  });

  it.each(['ROUTING_OWNER_ONLY', 'ROUTING_2FA_REQUIRED', 'ROUTING_DISABLED'])(
    'explains %s without an approval form',
    async (code) => {
      const { panel } = await openOrder({
        'GET /orders/7/routing-candidates': [fail(403, code)],
      });

      within(panel).getByText(km.errors[code]);
      expect(within(panel).queryByRole('button', { name: km.common.tryAgain })).toBeNull();
    },
  );

  it('shows an active decision without approval buttons', async () => {
    const decision = {
      ...SUBMITTED,
      status: 'reconciliation_required',
      outcome_code: 'reconciliation_required',
    };
    const { panel } = await openOrder({
      'GET /orders/7/routing-candidates': [routingAnswer({ activeDecision: decision })],
    });

    within(panel).getByText(routing.decisionStatuses.reconciliation_required);
    within(panel).getByText(routing.outcome.reconciliation_required);
    expect(within(panel).queryByRole('button', { name: `${routing.choose} Limblox` })).toBeNull();
    expect(within(panel).queryByRole('button', { name: `${routing.choose} Topix` })).toBeNull();
  });

  it('explains why an order is not eligible and lists no choices', async () => {
    const { panel } = await openOrder({
      'GET /orders/7/routing-candidates': [
        routingAnswer({
          eligibility: {
            eligible: false,
            code: 'already_sent_or_bound',
            reasons: ['already_sent_or_bound', 'attempt_exists'],
            message: null,
          },
        }),
      ],
    });

    within(panel).getByText(routing.notEligible);
    within(panel).getByText(routing.reasons.already_sent_or_bound);
    within(panel).getByText(routing.reasons.attempt_exists);
    expect(within(panel).queryByRole('button', { name: `${routing.choose} Limblox` })).toBeNull();
  });

  it('marks stale and ineligible candidates, and refreshes the list', async () => {
    const stale = {
      ...LIMBLOX,
      health: 'DEGRADED',
      eligible: false,
      ineligible_reasons: ['stock_stale', 'health_degraded'],
      availability: { ...LIMBLOX.availability, is_fresh: false },
    };
    const { user, requestsTo, panel } = await openOrder({
      'GET /orders/7/routing-candidates': [
        routingAnswer({ candidates: [preferred(TOPIX), stale] }),
        routingAnswer(),
      ],
    });

    within(panel).getByText(routing.staleHint);
    within(panel).getByText(routing.ineligible.stock_stale);
    within(panel).getByText(routing.ineligible.health_degraded);
    expect(within(panel).getByRole('button', { name: `${routing.choose} Limblox` }).disabled).toBe(true);

    await user.click(within(panel).getByRole('button', { name: routing.refresh }));
    await waitFor(() => expect(requestsTo('GET /orders/7/routing-candidates')).toHaveLength(2));
    await waitFor(() => expect(within(panel).getByRole('button', { name: `${routing.choose} Limblox` }).disabled).toBe(false));
  });

  it('shows an empty state when there is no verified candidate', async () => {
    const { panel } = await openOrder({
      'GET /orders/7/routing-candidates': [routingAnswer({ candidates: [] })],
    });

    within(panel).getByText(routing.noCandidates);
  });

  it('shows a load error with retry', async () => {
    const { user, panel } = await openOrder({
      'GET /orders/7/routing-candidates': [fail(500, 'SERVER_ERROR'), routingAnswer()],
    });

    within(panel).getByText(km.errors.SERVER_ERROR);
    await user.click(within(panel).getByRole('button', { name: km.common.tryAgain }));
    await within(panel).findByRole('button', { name: `${routing.choose} Limblox` });
  });

  it('keeps the dialog open and explains a revalidation failure', async () => {
    const { user, requestsTo, panel } = await openOrder({
      'POST /orders/7/routing-decisions': [fail(409, 'ROUTING_REVALIDATION_FAILED')],
    });

    await user.click(within(panel).getByRole('button', { name: `${routing.choose} Limblox` }));
    const dialog = screen.getByRole('dialog', { name: routing.confirm.title });
    await user.click(within(dialog).getByLabelText(routing.confirm.checkbox));
    await user.click(confirmButton(dialog));

    await within(dialog).findByText(km.errors.ROUTING_REVALIDATION_FAILED);
    expect(requestsTo('POST /orders/7/routing-decisions')).toHaveLength(1);
    expect(confirmButton(dialog).disabled).toBe(false);
  });
});
