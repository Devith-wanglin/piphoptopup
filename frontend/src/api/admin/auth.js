import adminClient from './client';

/** `two_factor`: 'code', 'trusted_device' (this browser needs no code) or 'off' (mock mode). */
export const getLoginOptions = () => adminClient.get('/login').then((r) => r.data.data);

export const login = (credentials) => adminClient.post('/login', credentials).then((r) => r.data.data);

export const logout = () => adminClient.post('/logout').then((r) => r.data);
