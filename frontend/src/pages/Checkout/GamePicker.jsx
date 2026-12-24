import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import { Badge } from '@/components/ui/badge';
import ChoiceCard from '../../components/ChoiceCard';
import km from '../../locales/km';
import GameEmblem from './GameEmblem';

const GRADIENTS = {
  mlbb: 'from-amber-400/40 via-cyan-500/20',
  freefire: 'from-orange-500/45 via-rose-700/20',
  roblox: 'from-red-500/40 via-slate-400/20',
};

/** How the customer gets what they bought. */
const getDelivery = ({ delivery_types: deliveryTypes, robux_send: robuxSend }) => {
  if (robuxSend?.in_stock) {
    return 'Robux';
  }

  return deliveryTypes.includes('pin_stock') ? km.games.code : km.games.direct;
};

export default function GamePicker({ games, value, onChange }) {
  return (
    <AnimatedBackgroundGroup>
      <div role="radiogroup" aria-label={km.fields.game} className="grid auto-cols-fr grid-flow-col gap-2.5 sm:gap-4">
        {games.map((game) => (
          <ChoiceCard
            key={game.slug}
            name="game"
            value={game.slug}
            isSelected={game.slug === value}
            onSelect={() => onChange(game.slug)}
            // The name of the button is only the game. How it is delivered is read after that.
            aria-labelledby={`game-${game.slug}`}
            aria-describedby={`game-${game.slug}-delivery`}
            className="items-center gap-2.5 px-1.5 pb-3 pt-4 text-center sm:gap-3 sm:pb-4 sm:pt-5"
          >
            <span
              aria-hidden="true"
              className={`absolute inset-0 -z-20 rounded-[inherit] bg-gradient-to-b to-transparent opacity-60 transition-opacity duration-300 peer-checked:opacity-100 ${GRADIENTS[game.slug]}`}
            />
            <GameEmblem slug={game.slug} className="size-12 drop-shadow-lg sm:size-16" />
            <span
              id={`game-${game.slug}`}
              className="text-balance text-[0.8125rem] font-semibold leading-[1.125rem] sm:text-base"
            >
              {game.name}
            </span>
            <Badge
              id={`game-${game.slug}-delivery`}
              variant="outline"
              className="mt-auto border-white/15 bg-black/30 px-2"
            >
              {getDelivery(game)}
            </Badge>
          </ChoiceCard>
        ))}
      </div>
    </AnimatedBackgroundGroup>
  );
}
