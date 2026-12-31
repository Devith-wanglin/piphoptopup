import adminClient from './client';

export const listPackages = (game) => adminClient.get('/packages', { params: { game } }).then((r) => r.data);

export const createPackage = (pkg) => adminClient.post('/packages', pkg).then((r) => r.data.data);

export const updatePackage = (id, changes) => adminClient.patch(`/packages/${id}`, changes).then((r) => r.data.data);

/** The routes of Robux with their live stock. The two functions below also answer with the new list. */
export const listRobuxRoutes = () => adminClient.get('/roblox/routes').then((r) => r.data.data);

export const pauseRobuxRoute = (route, isPaused) =>
  adminClient.patch(`/roblox/routes/${route}`, { is_paused: isPaused }).then((r) => r.data.data);

/** The products of GameCore. The functions below also answer with the new list. */
export const listGameCore = () => adminClient.get('/roblox/gamecore').then((r) => r.data.data);

export const syncGameCore = () => adminClient.post('/roblox/gamecore/sync').then((r) => r.data.data);

export const linkGameCoreProduct = (id) => adminClient.post(`/roblox/gamecore/products/${id}/link`).then((r) => r.data.data);

export const pauseGameCoreProduct = (id, isPaused) =>
  adminClient.patch(`/roblox/gamecore/products/${id}`, { is_paused: isPaused }).then((r) => r.data.data);

export const setGameCorePrices = (kind, markupPercent) =>
  adminClient.post('/roblox/gamecore/prices', { kind, markup_percent: markupPercent }).then((r) => r.data.data);

export const setRoutePrices = (route, markupPercent) =>
  adminClient.post(`/roblox/routes/${route}/prices`, { markup_percent: markupPercent }).then((r) => r.data.data);
