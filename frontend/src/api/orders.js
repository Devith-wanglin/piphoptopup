import client from './client';

export const createOrder = (payload) =>
  client.post('/orders', payload).then((r) => r.data);

export const pollOrder = (publicToken, signal) =>
  client.get(`/orders/t/${publicToken}`, { signal }).then((r) => r.data);

// The PIN has its own request with the token in the body, because anyone could guess an order number.
export const showPin = (orderNumber, publicToken) =>
  client.post(`/orders/${orderNumber}/pin`, { public_token: publicToken }).then((r) => r.data.data);
