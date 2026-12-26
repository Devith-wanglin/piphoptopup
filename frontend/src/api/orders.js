import client from './client';

export const createOrder = (payload) =>
  client.post('/orders', payload).then((r) => r.data);

export const pollOrder = (publicToken, signal) =>
  client.get(`/orders/t/${publicToken}`, { signal }).then((r) => r.data);
