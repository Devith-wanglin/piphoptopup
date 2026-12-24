import client from './client';

export const lookupRoblox = ({ username }) => client.post('/roblox/lookup', { username }).then((r) => r.data);
