import adminClient from './client';

export const getActionCenterSummary = () => adminClient.get('/action-center/summary').then((r) => r.data.data);

export const listActionCenterIssues = (filters) =>
  adminClient.get('/action-center/issues', { params: filters }).then((r) => r.data);

export const getActionCenterIssue = (id) => adminClient.get(`/action-center/issues/${id}`).then((r) => r.data.data);

export const addActionCenterNote = (id, body) =>
  adminClient.post(`/action-center/issues/${id}/notes`, { body }).then((r) => r.data.data);

export const acknowledgeActionCenterIssue = (id) =>
  adminClient.patch(`/action-center/issues/${id}/acknowledge`).then((r) => r.data.data);

export const resolveActionCenterIssue = (id, note) =>
  adminClient.patch(`/action-center/issues/${id}/resolve`, { note }).then((r) => r.data.data);
