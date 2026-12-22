import { useEffect, useState } from 'react';

/**
 * Milliseconds left until `endsAt`, updated every second. Never below 0.
 */
export default function useCountdown(endsAt) {
  const [now, setNow] = useState(() => Date.now());

  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);

    return () => clearInterval(timer);
  }, []);

  return Math.max(0, endsAt - now);
}
