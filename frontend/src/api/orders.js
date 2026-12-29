import client, { fetchCsrfCookie } from './client';

/**
 * The same `idempotencyKey` again gives the order of the first request, not a second one. That order is older than the
 * answer. So `answered_at` has the time of the server now, for the time that is left to pay.
 */
export const createOrder = async (payload, idempotencyKey) => {
  await fetchCsrfCookie();

  return client
    .post('/orders', payload, { headers: { 'Idempotency-Key': idempotencyKey } })
    .then((r) => ({ ...r.data, answered_at: r.headers.date ?? r.data.created_at }));
};

export const pollOrder = (publicToken, signal) =>
  client.get(`/orders/t/${publicToken}`, { signal }).then((r) => r.data);

export const listMyOrders = (page) => client.get('/my/orders', { params: { page } }).then((r) => r.data);
