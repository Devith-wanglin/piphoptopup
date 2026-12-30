import { useEffect, useState } from 'react';
import { checkRobloxGroups } from '../api/roblox';

const NOTHING = { username: null, groups: null, error: null };

/**
 * Whether a group can send Robux to an account now. It asks when there is a username, and again after `reload`.
 */
export default function useRobloxGroups(username) {
  const [answer, setAnswer] = useState(NOTHING);
  const [attempt, setAttempt] = useState(1);

  useEffect(() => {
    if (!username) {
      return undefined;
    }

    const controller = new AbortController();
    checkRobloxGroups(username, controller.signal).then(
      (groups) => setAnswer({ username, groups, error: null }),
      (error) => {
        if (!controller.signal.aborted) {
          setAnswer({ username, groups: null, error });
        }
      },
    );

    return () => controller.abort();
  }, [username, attempt]);

  // The answer for another account does not count.
  const { groups, error } = answer.username === username ? answer : NOTHING;

  const reload = () => {
    setAnswer(NOTHING);
    setAttempt((previous) => previous + 1);
  };

  return { groups, error, isLoading: Boolean(username) && !groups && !error, reload };
}
