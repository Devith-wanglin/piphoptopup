import client from './client';

export const lookupFreeFire = ({ uid }) => client.post('/freefire/lookup', { uid }).then((r) => r.data);
