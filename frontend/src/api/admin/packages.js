import adminClient from './client';

export const listPackages = (game) => adminClient.get('/packages', { params: { game } }).then((r) => r.data);

export const createPackage = (pkg) => adminClient.post('/packages', pkg).then((r) => r.data.data);

export const updatePackage = (id, changes) => adminClient.patch(`/packages/${id}`, changes).then((r) => r.data.data);

/** The routes of Robux with their live stock. The two functions below also answer with the new list. */
export const listRobuxRoutes = () => adminClient.get('/roblox/routes').then((r) => r.data.data);

export const pauseRobuxRoute = (route, isPaused) =>
  adminClient.patch(`/roblox/routes/${route}`, { is_paused: isPaused }).then((r) => r.data.data);

export const setRoutePrices = (route, markupPercent) =>
  adminClient.post(`/roblox/routes/${route}/prices`, { markup_percent: markupPercent }).then((r) => r.data.data);
