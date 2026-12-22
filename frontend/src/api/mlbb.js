import client from './client';

export const lookupMlbb = ({ user_id, zone_id }) =>
  client.post('/mlbb/lookup', { user_id, zone_id }).then((r) => r.data);
