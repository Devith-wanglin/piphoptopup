import { CheckIcon, GlobeIcon, ShieldCheckIcon } from 'lucide-react';
import km from '../../locales/km';
import { splitSentences, translate } from '../../utils/translate';

/** The notice of Roblox is about gift cards. Robux need another one, and a shop can sell both. */
const listRobloxHighlights = ({ delivery_types: deliveryTypes, region_notice: cardNotice }) => [
  ...(deliveryTypes.includes('pin_stock') ? splitSentences(translate(cardNotice)) : []),
  ...(deliveryTypes.includes('api_direct') ? [km.robux.direct] : []),
];

/**
 * What the customer has to know before buying: for which accounts a game is, or how a gift card and Robux arrive.
 */
export default function RegionNotice({ game }) {
  const [Icon, title, highlights] =
    game.slug === 'roblox'
      ? [ShieldCheckIcon, km.roblox.howItWorks, listRobloxHighlights(game)]
      : [GlobeIcon, km.player.region, splitSentences(translate(game.region_notice))];

  // Nothing of Roblox is on sale right now. The next step says so.
  if (highlights.length === 0) {
    return null;
  }

  return (
    <div role="note" className="flex gap-3 rounded-2xl border border-white/10 bg-white/[0.04] p-3.5 text-sm">
      <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-primary/15 text-accent-foreground">
        <Icon aria-hidden="true" className="size-5" />
      </span>
      <div className="min-w-0">
        <p className="text-xs text-muted-foreground">{title}</p>
        <ul className="space-y-0.5 font-medium">
          {highlights.map((highlight) => (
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
