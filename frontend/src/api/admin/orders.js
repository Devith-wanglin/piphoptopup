import adminClient from './client';

export const listOrders = (filters) => adminClient.get('/orders', { params: filters }).then((r) => r.data);

export const getOrder = (id) => adminClient.get(`/orders/${id}`).then((r) => r.data.data);

export const resolvePaymentMismatch = (id, note) =>
  adminClient.patch(`/orders/${id}/payment-mismatch`, { note }).then((r) => r.data.data);

export const updateOrderStatus = (id, change) =>
  adminClient.patch(`/orders/${id}/status`, change).then((r) => r.data.data);
