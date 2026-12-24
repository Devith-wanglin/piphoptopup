import { useSearchParams } from 'react-router-dom';
import GameSelector from '../../components/GameSelector';
import kmAdmin from '../../locales/kmAdmin';
import { GAMES } from '../../utils/games';
import GamePackages from './GamePackages';

/**
 * The selected game lives in the URL, so a reload shows the same packages.
 */
export default function PackagesPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const gameSlug = searchParams.get('game') ?? GAMES[0].slug;

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.nav.packages}</h1>
      <div className="max-w-sm">
        <GameSelector games={GAMES} value={gameSlug} onChange={(game) => setSearchParams({ game })} />
      </div>
      <GamePackages key={gameSlug} gameSlug={gameSlug} />
    </>
  );
}
