import { useState } from 'react';
import { listGames } from '../../api/games';
import { lookupMlbb } from '../../api/mlbb';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import NumberField from '../../components/NumberField';
import useFetch from '../../hooks/useFetch';
import { getErrorMessage } from '../../utils/errorMessages';
import { splitPlayerId, validatePlayerId } from '../../utils/playerId';

// Phase 1 sells one game. Other games need their own ID form.
const GAME_SLUG = 'mlbb';

export default function PlayerStep({ initialPlayer, onConfirm }) {
  const { data, error: gamesError, isLoading, reload } = useFetch(listGames);
  const [userId, setUserId] = useState(initialPlayer?.user_id ?? '');
  const [zoneId, setZoneId] = useState(initialPlayer?.zone_id ?? '');
  const [player, setPlayer] = useState(initialPlayer);
  const [fieldErrors, setFieldErrors] = useState({});
  const [lookupError, setLookupError] = useState(null);
  const [isChecking, setIsChecking] = useState(false);

  const game = data?.games.find(({ slug }) => slug === GAME_SLUG);

  // A found player only belongs to the IDs that were checked.
  const resetResult = () => {
    setPlayer(null);
    setFieldErrors({});
    setLookupError(null);
  };

  const handleUserIdChange = (text) => {
    const pasted = splitPlayerId(text);

    setUserId(pasted ? pasted.userId : text.trim());
    if (pasted) {
      setZoneId(pasted.zoneId);
    }
    resetResult();
  };

  const handleZoneIdChange = (text) => {
    setZoneId(text.trim());
    resetResult();
  };

  const handleSubmit = async (event) => {
    event.preventDefault();
    const errors = validatePlayerId(userId, zoneId);

    setFieldErrors(errors);
    setLookupError(null);
    if (Object.keys(errors).length > 0) {
      return;
    }

    setIsChecking(true);
    try {
      setPlayer(await lookupMlbb({ user_id: userId, zone_id: zoneId }));
    } catch (error) {
      setLookupError(error);
    } finally {
      setIsChecking(false);
    }
  };

  return (
    <Card>
      <div>
        <h2 className="text-lg font-bold">{game?.name ?? 'Mobile Legends: Bang Bang'}</h2>
        <p className="text-sm text-slate-500">
          {isLoading ? 'Loading...' : game?.region_notice && `Region: ${game.region_notice}`}
        </p>
      </div>

      {gamesError && (
        <Alert>
          <p>{getErrorMessage(gamesError)}</p>
          <Button variant="secondary" onClick={reload}>
            Try again
          </Button>
        </Alert>
      )}
      {data && !game && <Alert>{getErrorMessage({ code: 'GAME_NOT_FOUND' })}</Alert>}

      <form noValidate onSubmit={handleSubmit} className="space-y-4">
        <div className="grid grid-cols-[2fr_1fr] gap-3">
          <NumberField
            id="user-id"
            label="User ID"
            placeholder="123456789"
            value={userId}
            error={fieldErrors.userId}
            disabled={isChecking}
            onChange={handleUserIdChange}
          />
          <NumberField
            id="zone-id"
            label="Zone ID"
            placeholder="1234"
            value={zoneId}
            error={fieldErrors.zoneId}
            disabled={isChecking}
            onChange={handleZoneIdChange}
          />
        </div>
        <p className="text-sm text-slate-500">
          Open your profile in the game to find your ID. You can paste it as 123456789 (1234).
        </p>
        {lookupError && <Alert>{getErrorMessage(lookupError)}</Alert>}
        {!player && (
          <Button type="submit" isLoading={isChecking} disabled={!game}>
            {isChecking ? 'Checking player...' : 'Check player'}
          </Button>
        )}
      </form>

      {player && (
        <div className="space-y-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
          <div role="status">
            <p className="text-sm text-emerald-800">Player found. Is this you?</p>
            <p className="break-words text-xl font-bold">{player.ign}</p>
          </div>
          <Button disabled={!game} onClick={() => onConfirm(game, player)}>
            Yes, choose a package
          </Button>
        </div>
      )}
    </Card>
  );
}
