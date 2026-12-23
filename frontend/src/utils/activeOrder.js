/**
 * Keeps the last order on the device. Phones often close the page while the customer pays in the bank app,
 * and a customer who cannot find the order again may pay twice.
 */
const STORAGE_KEY = 'topupkh.active_order';

const MAX_AGE_MS = 24 * 60 * 60 * 1000;

export const saveActiveOrder = (order) => {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(order));
  } catch {
    // The browser blocks storage. The order still works until the page is closed.
  }
};

/**
 * The saved status may be outdated, so it is left out. A paid order must never show its QR again.
 * An order can only be read with its token, so an entry without one is of no use.
 */
export const loadActiveOrder = () => {
  try {
    const order = JSON.parse(localStorage.getItem(STORAGE_KEY));

    return order?.public_token && Date.now() < order.localExpiresAt + MAX_AGE_MS ? { ...order, status: null } : null;
  } catch {
    return null;
  }
};

export const clearActiveOrder = () => {
  try {
    localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Nothing was saved.
  }
};
