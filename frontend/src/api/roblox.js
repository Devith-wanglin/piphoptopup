import client from './client';

/** Whether a group can send Robux to this account now, and which groups it could join. */
export const checkRobloxGroups = (username, signal) =>
  client.post('/roblox/groups', { username }, { signal }).then((r) => r.data);

export const lookupRoblox = ({ username }) => client.post('/roblox/lookup', { username }).then((r) => r.data);
