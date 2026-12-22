/**
 * The logged-in admin: { user, token }. It lives outside React, because the API client needs the token too.
 */
const STORAGE_KEY = 'topupkh.admin_session';

const load = () => {
  try {
    return JSON.parse(localStorage.getItem(STORAGE_KEY));
  } catch {
    return null;
  }
};

let session = load();
const listeners = new Set();

const publish = (next) => {
  session = next;
  listeners.forEach((listener) => listener());
};

export const getAdminSession = () => session;

export const saveAdminSession = (next) => {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
  } catch {
    // The browser blocks storage. The session still works until the page is closed.
  }
  publish(next);
};

export const clearAdminSession = () => {
  try {
    localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Nothing was saved.
  }
  publish(null);
};

export const subscribeToAdminSession = (listener) => {
  listeners.add(listener);

  return () => listeners.delete(listener);
};

// A login or logout in one tab counts for all tabs. The key is null when the whole storage was cleared.
window.addEventListener('storage', ({ key }) => {
  if (key === STORAGE_KEY || key === null) {
    publish(load());
  }
});
