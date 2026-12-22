import { useEffect, useState } from 'react';

const LOADING = { data: null, error: null, isLoading: true };

/**
 * Loads data when the component appears. `fetcher` must be the same function on every render.
 */
export default function useFetch(fetcher) {
  const [state, setState] = useState(LOADING);
  const [attempt, setAttempt] = useState(1);

  useEffect(() => {
    let isCurrent = true;

    fetcher()
      .then((data) => isCurrent && setState({ data, error: null, isLoading: false }))
      .catch((error) => isCurrent && setState({ data: null, error, isLoading: false }));

    return () => {
      isCurrent = false;
    };
  }, [fetcher, attempt]);

  const reload = () => {
    setState(LOADING);
    setAttempt((previous) => previous + 1);
  };

  return { ...state, reload };
}
