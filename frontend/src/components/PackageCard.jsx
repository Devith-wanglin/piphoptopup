import { GemIcon, GiftIcon, HexagonIcon, TicketIcon, ZapIcon } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import km from '../locales/km';
import { translate } from '../utils/translate';
import ChoiceCard from './ChoiceCard';
import Price from './Price';

const ICONS = {
  giftCard: { Icon: GiftIcon, className: 'from-red-500/30 to-slate-500/20 text-red-300' },
  pass: { Icon: TicketIcon, className: 'from-amber-500/30 to-orange-600/20 text-amber-300' },
  robux: { Icon: HexagonIcon, className: 'from-emerald-400/30 to-teal-600/20 text-emerald-300' },
  diamonds: { Icon: GemIcon, className: 'from-cyan-400/30 to-indigo-500/20 text-cyan-300' },
};

/** Only the name says what a top-up contains, for example "Weekly Diamond Pass", "Monthly Membership" or "100 Robux". */
const getKind = ({ name, delivery_type: deliveryType }) => {
  if (deliveryType === 'pin_stock') {
    return 'giftCard';
  }

  if (/robux/i.test(name)) {
    return 'robux';
  }

  return /pass|membership|pack/i.test(name) ? 'pass' : 'diamonds';
};

export default function PackageCard({ pkg, isSelected, isOutOfStock = false, disabled, onSelect }) {
  const { Icon, className } = ICONS[getKind(pkg)];

  return (
    <ChoiceCard
      name="package"
      value={pkg.id}
      isSelected={isSelected}
      disabled={disabled || isOutOfStock}
      onSelect={() => onSelect(pkg.id)}
      className="gap-1 p-3 sm:p-4"
    >
      <span className="font-semibold leading-6">{translate(pkg.name)}</span>
      <span className="flex items-center justify-between gap-1">
        <Price usd={pkg.sell_price_usd} khr={pkg.sell_price_khr} />
        <span
          aria-hidden="true"
          className={`grid size-9 shrink-0 place-items-center rounded-xl bg-gradient-to-br max-[359px]:size-7 sm:size-11 ${className}`}
        >
          <Icon className="size-5" />
        </span>
      </span>
      <span className="flex gap-1 text-xs text-emerald-300">
        <ZapIcon aria-hidden="true" className="mt-1 size-3.5 shrink-0" />
        <span>
          {/* On a phone the icon has to say this, so that the cards stay small. */}
          <span className="sr-only sm:not-sr-only">{km.packages.delivery}</span> {translate(pkg.delivery_time)}
        </span>
      </span>
      {isOutOfStock && (
        <Badge variant="destructive" className="mt-1 justify-start rounded-lg px-2 text-left">
          {km.liveStock.out_of_stock}
        </Badge>
      )}
      {pkg.badge_note && (
        <Badge variant="warning" className="mt-1 justify-start rounded-lg px-2 text-left">
          {translate(pkg.badge_note)}
        </Badge>
      )}
    </ChoiceCard>
  );
}
