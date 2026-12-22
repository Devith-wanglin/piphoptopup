import client from './client';

export const listGames = () => client.get('/games').then((r) => r.data);
