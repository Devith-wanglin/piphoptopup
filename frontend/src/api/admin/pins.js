import adminClient from './client';

export const listPins = (filters) => adminClient.get('/roblox/pins', { params: filters }).then((r) => r.data);

export const addPins = (pins) => adminClient.post('/roblox/pins', pins).then((r) => r.data.data);
