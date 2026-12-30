import { useCallback, useEffect, useRef, useState } from 'react';
import { getRobloxStock } from '../api/stock';

export const CUSTOMER_POLL_MS = 120_000;

export const ADMIN_POLL_MS = 60_000;

// How long the last answer still counts when the next one is late. An older number must not stop a sale any more.
const LATE_MS = 60_000;

/**
 * `stock` is the last answer of GET /stock/roblox, or null when there is none that is new enough. It asks again after
 * `pollMs` while the page is visible, and at once with `reload`. Without `isEnabled` it asks nothing.
 */
export default function useRobloxLiveStock(isEnabled, pollMs = CUSTOMER_POLL_MS) {
  const [stock, setStock] = useState(null);
  const loadNow = useRef(null);

  useEffect(() => {
    if (!isEnabled) {
      return undefined;
    }

    const controller = new AbortController();
    let loadedAt;
    let pollTimer;
    let trustTimer;

    const loadIfVisible = () => {
      if (document.visibilityState === 'visible') {
        load();
      }
    };

    const load = async () => {
      loadedAt = Date.now();
      clearInterval(pollTimer);
      pollTimer = setInterval(loadIfVisible, pollMs);
      try {
        const answer = await getRobloxStock(controller.signal);
        if (!controller.signal.aborted) {
          setStock(answer);
          clearTimeout(trustTimer);
          trustTimer = setTimeout(() => setStock(null), pollMs + LATE_MS);
        }
      } catch {
        // The last answer stays until trustTimer ends. Nobody has to know, because the sale goes on without the number.
      }
    };

    const handleVisibilityChange = () => {
      if (Date.now() - loadedAt >= pollMs) {
        loadIfVisible();
      }
    };

    load();
    loadNow.current = load;
    document.addEventListener('visibilitychange', handleVisibilityChange);

    return () => {
      loadNow.current = null;
      controller.abort();
      clearInterval(pollTimer);
      clearTimeout(trustTimer);
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
  }, [isEnabled, pollMs]);

  const reload = useCallback(() => loadNow.current?.(), []);

  return { stock, reload };
}
