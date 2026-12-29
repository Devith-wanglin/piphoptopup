import client, { fetchCsrfCookie } from './client';

export const register = async (account) => {
  await fetchCsrfCookie();

  return client.post('/auth/register', account).then((r) => r.data.data);
};

export const login = async (credentials) => {
  await fetchCsrfCookie();

  return client.post('/auth/login', credentials).then((r) => r.data.data);
};

export const logout = async () => {
  await fetchCsrfCookie();

  return client.post('/auth/logout').then((r) => r.data);
};

/** The logged-in customer. A guest gets the error UNAUTHENTICATED. */
export const getCustomer = () => client.get('/auth/me').then((r) => r.data.data);
