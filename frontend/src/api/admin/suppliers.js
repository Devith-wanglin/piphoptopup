import adminClient from './client';

export const listSuppliers = () => adminClient.get('/suppliers').then((r) => r.data.data);

/** `changes` has `low_balance_usd`, or `balance_usd` for a supplier that cannot tell us the balance. */
export const updateBalance = (code, changes) => adminClient.patch(`/suppliers/${code}`, changes).then((r) => r.data.data);

export const listMappings = (filters) => adminClient.get('/inventory/mappings', { params: filters }).then((r) => r.data);

export const updateMapping = (id, change) =>
  adminClient.patch(`/inventory/mappings/${id}`, change).then((r) => r.data.data);
