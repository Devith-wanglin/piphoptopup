import { GlobeIcon } from 'lucide-react';
import { useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { listGames } from '../../api/games';
import { hasLookup } from '../../api/players';
import GameSelector from '../../components/GameSelector';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import { getErrorMessage } from '../../utils/errorMessages';
import { translate } from '../../utils/translate';
import PlayerForm from './PlayerForm';
import RobloxForm from './RobloxForm';

export default function PlayerStep({ initialGameSlug, initialPlayer, onConfirm }) {
  const { data, error, isLoading, reload } = useFetch(listGames);
  const [gameSlug, setGameSlug] = useState(initialGameSlug);

  // A game that this version of the app does not know is not offered.
  const games = data?.games.filter(({ slug }) => hasLookup(slug) || slug === 'roblox') ?? [];
  const game = games.find(({ slug }) => slug === gameSlug) ?? games[0];
  const Form = game?.slug === 'roblox' ? RobloxForm : PlayerForm;

  return (
    <Card>
      <CardHeader>
        <CardTitle>
          <h2>{km.player.chooseGame}</h2>
        </CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {isLoading && (
          <div role="status" className="flex flex-col gap-4">
            <span className="sr-only">{km.player.loadingGames}</span>
            <Skeleton className="h-12" />
            <Skeleton className="h-16" />
            <Skeleton className="h-32" />
          </div>
        )}
        {error && (
          <Alert variant="destructive">
            <AlertDescription className="flex flex-col items-start gap-3">
              {getErrorMessage(error)}
              <Button variant="outline" onClick={reload}>
                {km.common.tryAgain}
              </Button>
            </AlertDescription>
          </Alert>
        )}
        {data && !game && (
          <Alert variant="destructive">
            <AlertDescription>{getErrorMessage({ code: 'GAME_NOT_FOUND' })}</AlertDescription>
          </Alert>
        )}
        {game && (
          <>
            <GameSelector games={games} value={game.slug} onChange={setGameSlug} />
            {game.region_notice && (
              <Alert role="note">
                <GlobeIcon aria-hidden="true" />
                <AlertTitle>{km.player.region}</AlertTitle>
                <AlertDescription>{translate(game.region_notice)}</AlertDescription>
              </Alert>
            )}
            <Form
              key={game.slug}
              game={game}
              initialPlayer={game.slug === initialGameSlug ? initialPlayer : null}
              onConfirm={(player) => onConfirm(game, player)}
            />
          </>
        )}
      </CardContent>
    </Card>
  );
}
