import adminClient from './client';

export const listPackages = (game) => adminClient.get('/packages', { params: { game } }).then((r) => r.data);

export const createPackage = (pkg) => adminClient.post('/packages', pkg).then((r) => r.data.data);

export const updatePackage = (id, changes) => adminClient.patch(`/packages/${id}`, changes).then((r) => r.data.data);

export const pauseRobux = (isPaused) =>
  adminClient.patch('/roblox/robux', { robux_paused: isPaused }).then((r) => r.data.data);
