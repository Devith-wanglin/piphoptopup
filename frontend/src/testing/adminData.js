import { ok } from './fakeApi';

export const ORDER = {
  id: 7,
  order_number: 'TKH-20250101-0007',
  status: 'manual_review',
  game: 'mlbb',
  package_name: '56 Diamonds',
  delivery_type: 'api_direct',
  player_id: '123456789',
  zone_id: '1234',
  player_name: 'ProGamerKH',
  amount_usd: '0.99',
  amount_khr: 4000,
  cost_usd: '0.80',
  profit_usd: '0.19',
  supplier_ref: null,
  payment_mismatch_flag: false,
  created_at: '2025-01-01T12:00:00Z',
  completed_at: null,
  fulfillment_attempts: [],
};

export const orderList = (orders, meta = {}) =>
  ok({ data: orders, meta: { current_page: 1, per_page: 20, total: orders.length, last_page: 1, ...meta } });
