import adminClient from './client';

export const listSuppliers = () => adminClient.get('/suppliers').then((r) => r.data.data);

export const setBalanceLimit = (code, limitUsd) =>
  adminClient.patch(`/suppliers/${code}`, { low_balance_usd: limitUsd }).then((r) => r.data.data);

export const listMappings = (filters) => adminClient.get('/inventory/mappings', { params: filters }).then((r) => r.data);

export const updateMapping = (id, change) =>
  adminClient.patch(`/inventory/mappings/${id}`, change).then((r) => r.data.data);
