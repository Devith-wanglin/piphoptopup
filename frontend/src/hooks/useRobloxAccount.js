import { useState } from 'react';
import { lookupPlayer } from '../api/players';
import { isRobloxUsername } from '../utils/playerId';

/**
 * The account that gets the Robux. The page and the window "AGE + LIMIT" share it, so a customer checks it only once.
 */
export default function useRobloxAccount(initialPlayer) {
  const [username, setUsername] = useState(initialPlayer?.playerId ?? '');
  // Only a checked account has a user ID. The player of an earlier order has none, and is checked again.
  const [account, setAccount] = useState(initialPlayer?.userId ? initialPlayer : null);
  const [isUsernameWrong, setIsUsernameWrong] = useState(false);
  const [error, setError] = useState(null);
  const [isChecking, setIsChecking] = useState(false);

  const resetResult = () => {
    setAccount(null);
    setIsUsernameWrong(false);
    setError(null);
  };

  const changeUsername = (text) => {
    setUsername(text.trim().replace(/^@/, ''));
    resetResult();
  };

  const check = async () => {
    resetResult();
    if (!isRobloxUsername(username)) {
      setIsUsernameWrong(true);
      return;
    }

    setIsChecking(true);
    try {
      setAccount(await lookupPlayer('roblox', { playerId: username }));
    } catch (lookupError) {
      setError(lookupError);
    } finally {
      setIsChecking(false);
    }
  };

  return { username, account, isUsernameWrong, error, isChecking, changeUsername, check };
}
