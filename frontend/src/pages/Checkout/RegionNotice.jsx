import { CheckIcon, GlobeIcon, ShieldCheckIcon } from 'lucide-react';
import km from '../../locales/km';
import { splitSentences, translate } from '../../utils/translate';

/**
 * What the customer has to know before buying: for which accounts a game is, or how a gift card arrives.
 */
export default function RegionNotice({ game }) {
  const [Icon, title] =
    game.slug === 'roblox' ? [ShieldCheckIcon, km.roblox.howItWorks] : [GlobeIcon, km.player.region];

  return (
    <div role="note" className="flex gap-3 rounded-2xl border border-white/10 bg-white/[0.04] p-3.5 text-sm">
      <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-primary/15 text-accent-foreground">
        <Icon aria-hidden="true" className="size-5" />
      </span>
      <div className="min-w-0">
        <p className="text-xs text-muted-foreground">{title}</p>
        <ul className="space-y-0.5 font-medium">
          {splitSentences(translate(game.region_notice)).map((highlight) => (
            <li key={highlight} className="flex gap-1.5">
              <CheckIcon aria-hidden="true" className="mt-1 size-4 shrink-0 text-success" />
              <span className="min-w-0 break-words">{highlight}</span>
            </li>
          ))}
        </ul>
      </div>
    </div>
  );
}
