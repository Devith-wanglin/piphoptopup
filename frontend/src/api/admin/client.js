import { clearAdminSession, getAdminSession } from '../../utils/adminSession';
import { createClient } from '../client';

// Separate from the guest client, so that guest requests never carry the admin token.
const adminClient = createClient('/admin');

adminClient.interceptors.request.use((config) => {
  const session = getAdminSession();

  if (session) {
    config.headers.Authorization = `Bearer ${session.token}`;
  }

  return config;
});

// The token has expired or was revoked. AdminLayout sees that the session is gone and opens the login page.
adminClient.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.code === 'UNAUTHENTICATED') {
      clearAdminSession();
    }

    return Promise.reject(error);
  },
);

export default adminClient;
