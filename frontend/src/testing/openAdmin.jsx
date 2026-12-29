import { render } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { vi } from 'vitest';
import adminClient from '../api/admin/client';
import client from '../api/client';
import App from '../App';
// App loads this file on demand. Loading it here keeps the first test of a file from waiting for it.
import '../pages/Admin/AdminRoutes';
import { clearAdminSession, saveAdminSession } from '../utils/adminSession';
import { createFakeApi } from './fakeApi';
import { stubModals } from './stubModals';

const SESSION = {
  user: { id: 1, name: 'Admin', email: 'admin@topupkh.com', role: 'admin' },
  token: 'test-token',
};

/**
 * Opens an admin page in the whole app, with a fake API behind it.
 */
export const openAdmin = (path, answers, { isLoggedIn = true } = {}) => {
  const { adapter, requests } = createFakeApi(answers);

  adminClient.defaults.adapter = adapter;
  // The stock of LimbLox in the menu comes from the public API.
  client.defaults.adapter = adapter;
  // jsdom cannot scroll.
  window.scrollTo = vi.fn();
  stubModals();
  if (isLoggedIn) {
    saveAdminSession(SESSION);
  } else {
    clearAdminSession();
  }

  render(
    <MemoryRouter initialEntries={[path]}>
      <App />
    </MemoryRouter>,
  );

  return {
    user: userEvent.setup(),
    requestsTo: (url) => requests.filter((request) => request.url === url),
  };
};
