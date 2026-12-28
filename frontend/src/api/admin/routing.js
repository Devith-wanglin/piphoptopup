import adminClient from './client';

export const getRoutingCandidates = (orderId) =>
  adminClient.get(`/orders/${orderId}/routing-candidates`).then((r) => r.data.data);

export const createRoutingDecision = (orderId, payload) =>
  adminClient.post(`/orders/${orderId}/routing-decisions`, payload).then((r) => r.data.data);
