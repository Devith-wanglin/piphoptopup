import { useState } from 'react';
import { Skeleton } from '@/components/ui/skeleton';
import { listGames } from '../../api/games';
import { hasLookup } from '../../api/players';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import ErrorAlert from './ErrorAlert';
import GamePicker from './GamePicker';
import PlayerForm from './PlayerForm';
import RegionNotice from './RegionNotice';
import RobloxForm from './Roblox/RobloxForm';

export default function PlayerStep({ initialGameSlug, initialPlayer, onConfirm }) {
  const { data, error, isLoading, reload } = useFetch(listGames);
  const [gameSlug, setGameSlug] = useState(initialGameSlug);

  // A game that this version of the app does not know is not offered.
  const games = data?.games.filter(({ slug }) => hasLookup(slug)) ?? [];
  const game = games.find(({ slug }) => slug === gameSlug) ?? games[0];
  const isRoblox = game?.slug === 'roblox';
  const Form = isRoblox ? RobloxForm : PlayerForm;

  return (
    <div className="flex flex-col gap-4 sm:gap-5">
      <h2 className="text-lg font-semibold">{km.player.chooseGame}</h2>
      {isLoading && (
        // As high as the games and the form, so that the page does not jump when they arrive.
        <div role="status" className="flex flex-col gap-4 sm:gap-5">
          <span className="sr-only">{km.player.loadingGames}</span>
          <div className="grid grid-cols-3 gap-2.5 sm:gap-4">
            <Skeleton className="h-44 rounded-2xl" />
            <Skeleton className="h-44 rounded-2xl" />
            <Skeleton className="h-44 rounded-2xl" />
          </div>
          <Skeleton className="h-20 rounded-2xl" />
          <Skeleton className="h-36 rounded-2xl" />
          <Skeleton className="h-12 rounded-xl" />
        </div>
      )}
      {error && <ErrorAlert error={error} onRetry={reload} />}
      {data && !game && <ErrorAlert error={{ code: 'GAME_NOT_FOUND' }} />}
      {game && (
        <>
          <GamePicker games={games} value={game.slug} onChange={setGameSlug} />
          {/* The notice of Roblox is about gift cards only, so it is in their form. */}
          {!isRoblox && game.region_notice && <RegionNotice game={game} />}
          <Form
            key={game.slug}
            game={game}
            initialPlayer={game.slug === initialGameSlug ? initialPlayer : null}
            onConfirm={(player) => onConfirm(game, player)}
          />
        </>
      )}
    </div>
  );
}
