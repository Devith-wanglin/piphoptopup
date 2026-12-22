import client from './client';

export const listPackages = (game) =>
  client.get('/packages', { params: { game } }).then((r) => r.data);
