import client from './client';

export const createOrder = (payload) =>
  client.post('/orders', payload).then((r) => r.data);

<<<<<<< HEAD
export const pollOrder = (publicToken, signal) =>
  client.get(`/orders/t/${publicToken}`, { signal }).then((r) => r.data);
=======
// The PIN has its own request with the token of the order, because anyone could guess an order number.
export const showPin = (orderNumber, pinToken) =>
  client.post(`/orders/${orderNumber}/pin`, { pin_token: pinToken }).then((r) => r.data.data);

export const pollOrder = (orderNumber, signal) =>
  client.get(`/orders/${orderNumber}`, { signal }).then((r) => r.data);
>>>>>>> origin/main
