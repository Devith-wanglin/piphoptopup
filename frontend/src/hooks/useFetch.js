import { useCallback, useEffect, useState } from 'react';

const LOADING = { data: null, error: null, isLoading: true, loadedAt: null, loadedBy: null };

/**
 * Loads data when the component appears. `fetcher` must be the same function on every render.
 *
 * `reload` clears the data first. `refresh` keeps it on the screen, also when the refresh fails. Then there is `data`
 * from `loadedAt` and an `error` at the same time, and the page must say so (StaleNotice). Both stay the same function, so
 * an effect with a timer can use them.
 */
export default function useFetch(fetcher) {
  const [state, setState] = useState(LOADING);
  const [attempt, setAttempt] = useState(1);

  useEffect(() => {
    let isCurrent = true;

    fetcher()
      .then(
        (data) =>
          isCurrent &&
          setState({ data, error: null, isLoading: false, loadedAt: new Date().toISOString(), loadedBy: fetcher }),
      )
      .catch(
        (error) =>
          isCurrent &&
          setState((previous) => {
            // Data of another fetcher, for example of another page, is not old data of this one. And an account that
            // lost its access must not keep seeing the data.
            const isStillValid = previous.loadedBy === fetcher && error.code !== 'FORBIDDEN';

            return { ...(isStillValid ? previous : LOADING), error, isLoading: false };
          }),
      );

    return () => {
      isCurrent = false;
    };
  }, [fetcher, attempt]);

  const reload = useCallback(() => {
    setState(LOADING);
    setAttempt((previous) => previous + 1);
  }, []);

  const refresh = useCallback(() => {
    setState((previous) => ({ ...previous, isLoading: true }));
    setAttempt((previous) => previous + 1);
  }, []);

  return {
    data: state.data,
    error: state.error,
    isLoading: state.isLoading,
    loadedAt: state.loadedAt,
    reload,
    refresh,
  };
}
