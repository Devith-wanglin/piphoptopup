import { useEffect, useRef, useState } from 'react';
import { listRuns, refreshSupplier } from '../api/admin/inventory';

const POLL_MS = 2000;
// Two minutes. The queue delivers paid orders first, so a check can wait.
const MAX_POLLS = 60;

const IDLE = { isChecking: false, runs: null, error: null };

const isOpen = ({ status }) => status === 'queued' || status === 'running';

/**
 * Starts a check of a supplier and waits for its real result. `runs` are the finished ones, or still open ones after two
 * minutes. `onDone` is called when there may be new data.
 */
export default function useSupplierRefresh(code, onDone) {
  const [state, setState] = useState(IDLE);
  const isMounted = useRef(false);

  useEffect(() => {
    isMounted.current = true;

    return () => {
      isMounted.current = false;
    };
  }, []);

  const start = async () => {
    setState({ ...IDLE, isChecking: true });
    try {
      let runs = await refreshSupplier(code);
      const ids = runs.map(({ id }) => id);

      for (let poll = 0; poll < MAX_POLLS && isMounted.current; poll += 1) {
        runs = await listRuns(code, ids);
        if (!runs.some(isOpen)) {
          break;
        }
        await new Promise((resolve) => {
          setTimeout(resolve, POLL_MS);
        });
      }
      if (isMounted.current) {
        setState({ ...IDLE, runs });
        onDone();
      }
    } catch (error) {
      if (isMounted.current) {
        setState({ ...IDLE, error });
      }
    }
  };

  return { ...state, start };
}
