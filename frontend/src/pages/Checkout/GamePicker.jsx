import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import { Badge } from '@/components/ui/badge';
import ChoiceCard from '../../components/ChoiceCard';
import km from '../../locales/km';
import GameEmblem from './GameEmblem';

const LOOKS = {
  mlbb: { gradient: 'from-amber-400/40 via-cyan-500/20', delivery: km.games.direct },
  freefire: { gradient: 'from-orange-500/45 via-rose-700/20', delivery: km.games.direct },
  roblox: { gradient: 'from-red-500/40 via-slate-400/20', delivery: km.games.code },
};

export default function GamePicker({ games, value, onChange }) {
  return (
    <AnimatedBackgroundGroup>
      <div role="radiogroup" aria-label={km.fields.game} className="grid auto-cols-fr grid-flow-col gap-2.5 sm:gap-4">
        {games.map(({ slug, name }) => (
          <ChoiceCard
            key={slug}
            name="game"
            value={slug}
            isSelected={slug === value}
            onSelect={() => onChange(slug)}
            // The name of the button is only the game. How it is delivered is read after that.
            aria-labelledby={`game-${slug}`}
            aria-describedby={`game-${slug}-delivery`}
            className="items-center gap-2.5 px-1.5 pb-3 pt-4 text-center sm:gap-3 sm:pb-4 sm:pt-5"
          >
            <span
              aria-hidden="true"
              className={`absolute inset-0 -z-20 rounded-[inherit] bg-gradient-to-b to-transparent opacity-60 transition-opacity duration-300 peer-checked:opacity-100 ${LOOKS[slug].gradient}`}
            />
            <GameEmblem slug={slug} className="size-12 drop-shadow-lg sm:size-16" />
            <span
              id={`game-${slug}`}
              className="text-balance text-[0.8125rem] font-semibold leading-[1.125rem] sm:text-base"
            >
              {name}
            </span>
            <Badge id={`game-${slug}-delivery`} variant="outline" className="mt-auto border-white/15 bg-black/30 px-2">
              {LOOKS[slug].delivery}
            </Badge>
          </ChoiceCard>
        ))}
      </div>
    </AnimatedBackgroundGroup>
  );
}
