import adminClient from './client';

export const getAlertSummary = () => adminClient.get('/alerts/summary').then((r) => r.data.data);

export const listAlerts = (filters) => adminClient.get('/alerts', { params: filters }).then((r) => r.data);

export const getAlert = (id) => adminClient.get(`/alerts/${id}`).then((r) => r.data.data);

export const acknowledgeAlert = (id) => adminClient.patch(`/alerts/${id}/acknowledge`).then((r) => r.data.data);

export const resolveAlert = (id, note) =>
  adminClient.patch(`/alerts/${id}/resolve`, { note }).then((r) => r.data.data);
