import adminClient from './client';

export const getStockSummary = () => adminClient.get('/inventory/summary').then((r) => r.data.data);

export const listStock = (filters) => adminClient.get('/inventory/items', { params: filters }).then((r) => r.data);

export const listStockHistory = (filters) =>
  adminClient.get('/inventory/history', { params: filters }).then((r) => r.data);

export const getStockTrends = (range) =>
  adminClient.get('/inventory/trends', { params: { range } }).then((r) => r.data.data);

export const refreshSupplier = (code) => adminClient.post(`/suppliers/${code}/refresh`).then((r) => r.data.data);

export const listRuns = (code, ids) =>
  adminClient.get(`/suppliers/${code}/runs`, { params: { ids } }).then((r) => r.data.data);
