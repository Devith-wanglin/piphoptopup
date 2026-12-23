import { CircleCheckIcon } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { FieldDescription, FieldGroup } from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import { lookupPlayer } from '../../api/players';
import NumberField from '../../components/NumberField';
import km from '../../locales/km';
import { getErrorMessage } from '../../utils/errorMessages';
import { splitPlayerId, validatePlayerId } from '../../utils/playerId';

// One entry per input_type of the games.
const FORMS = {
  uid_zone: {
    hasZone: true,
    label: km.fields.userId,
    example: '123456789',
    hint: km.player.userIdHint,
  },
  uid: {
    hasZone: false,
    label: km.player.uid,
    example: '1234567890',
    hint: km.player.uidHint,
  },
};

/**
 * Asks for the IDs that the game needs, and shows the name of the player before the customer continues.
 */
export default function PlayerForm({ game, initialPlayer, onConfirm }) {
  const { hasZone, label, example, hint } = FORMS[game.input_type];
  const [playerId, setPlayerId] = useState(initialPlayer?.playerId ?? '');
  const [zoneId, setZoneId] = useState(initialPlayer?.zoneId ?? '');
  const [player, setPlayer] = useState(initialPlayer);
  const [fieldErrors, setFieldErrors] = useState({});
  const [lookupError, setLookupError] = useState(null);
  const [isChecking, setIsChecking] = useState(false);

  // A found player only belongs to the IDs that were checked.
  const resetResult = () => {
    setPlayer(null);
    setFieldErrors({});
    setLookupError(null);
  };

  const handlePlayerIdChange = (text) => {
    const pasted = hasZone && splitPlayerId(text);

    setPlayerId(pasted ? pasted.playerId : text.trim());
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
    const errors = validatePlayerId({ playerId, zoneId }, hasZone);

    setFieldErrors(errors);
    setLookupError(null);
    if (Object.keys(errors).length > 0) {
      event.currentTarget.elements[errors.playerId ? 'player-id' : 'zone-id'].focus();
      return;
    }

    setIsChecking(true);
    try {
      setPlayer(await lookupPlayer(game.slug, { playerId, zoneId }));
    } catch (error) {
      setLookupError(error);
    } finally {
      setIsChecking(false);
    }
  };

  return (
    <>
      <form noValidate onSubmit={handleSubmit}>
        <FieldGroup className="gap-4">
          <div className={hasZone ? 'grid grid-cols-[2fr_1fr] gap-3' : undefined}>
            <NumberField
              id="player-id"
              label={label}
              placeholder={example}
              value={playerId}
              error={fieldErrors.playerId}
              disabled={isChecking}
              onChange={handlePlayerIdChange}
            />
            {hasZone && (
              <NumberField
                id="zone-id"
                label={km.fields.zoneId}
                placeholder="1234"
                value={zoneId}
                error={fieldErrors.zoneId}
                disabled={isChecking}
                onChange={handleZoneIdChange}
              />
            )}
          </div>
          <FieldDescription>{hint}</FieldDescription>
          {lookupError && (
            <Alert variant="destructive">
              <AlertDescription>{getErrorMessage(lookupError)}</AlertDescription>
            </Alert>
          )}
          {!player && (
            <Button type="submit" size="lg" disabled={isChecking}>
              {isChecking && <Spinner aria-hidden="true" data-icon="inline-start" />}
              {isChecking ? km.player.checking : km.player.check}
            </Button>
          )}
        </FieldGroup>
      </form>

      {player && (
        <>
          <Alert role="status" variant="success">
            <CircleCheckIcon aria-hidden="true" />
            <AlertTitle>{km.player.found}</AlertTitle>
            <AlertDescription>
              <p className="break-words text-xl font-bold">{player.name}</p>
              {player.region && <p>{km.player.regionOf(km.regions[player.region] ?? player.region)}</p>}
            </AlertDescription>
          </Alert>
          <Button size="lg" onClick={() => onConfirm(player)}>
            {km.player.confirm}
          </Button>
        </>
      )}
    </>
  );
}
