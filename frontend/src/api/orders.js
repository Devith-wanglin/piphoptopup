import client from './client';

export const createOrder = (payload) =>
  client.post('/orders', payload).then((r) => r.data);

export const pollOrder = (orderNumber, signal) =>
  client.get(`/orders/${orderNumber}`, { signal }).then((r) => r.data);
