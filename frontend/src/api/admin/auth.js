import adminClient from './client';

export const login = (credentials) => adminClient.post('/login', credentials).then((r) => r.data.data);

export const logout = () => adminClient.post('/logout').then((r) => r.data);
