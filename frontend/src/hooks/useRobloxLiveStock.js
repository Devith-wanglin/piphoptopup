import { useEffect, useState } from 'react';
import { getRobloxStock } from '../api/stock';

const POLL_INTERVAL_MS = 30_000;

// Without a new answer, a number older than this must not stop a sale any more.
const TRUST_MS = 2 * 60 * 1000;

/**
 * The last answer of GET /stock/roblox, or null when there is none that is new enough. It asks again every 30 seconds
 * while the page is visible. Without `isEnabled` it asks nothing.
 */
export default function useRobloxLiveStock(isEnabled) {
  const [stock, setStock] = useState(null);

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
      pollTimer = setInterval(loadIfVisible, POLL_INTERVAL_MS);
      try {
        const answer = await getRobloxStock(controller.signal);
        if (!controller.signal.aborted) {
          setStock(answer);
          clearTimeout(trustTimer);
          trustTimer = setTimeout(() => setStock(null), TRUST_MS);
        }
      } catch {
        // The last answer stays until trustTimer ends. Nobody has to know, because the sale goes on without the number.
      }
    };

    const handleVisibilityChange = () => {
      if (Date.now() - loadedAt >= POLL_INTERVAL_MS) {
        loadIfVisible();
      }
    };

    load();
    document.addEventListener('visibilitychange', handleVisibilityChange);

    return () => {
      controller.abort();
      clearInterval(pollTimer);
      clearTimeout(trustTimer);
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
  }, [isEnabled]);

  return stock;
}
