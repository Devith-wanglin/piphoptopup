import client from './client';

export const getRobloxStock = (signal) => client.get('/stock/roblox', { signal }).then((r) => r.data);
