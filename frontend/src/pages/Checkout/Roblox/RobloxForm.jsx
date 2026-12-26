import { GiftIcon, HexagonIcon } from 'lucide-react';
import { useState } from 'react';
import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import { Badge } from '@/components/ui/badge';
import ChoiceCard from '../../../components/ChoiceCard';
import km from '../../../locales/km';
import { isRobux } from '../../../utils/robux';
import GiftCardForm from './GiftCardForm';
import RobuxForm from './RobuxForm';

// On a phone, the badges break into lines. "1–2 minutes" could then read like "2 minutes",
// and "not stuck in Pending" like "stuck in Pending".
const TOGETHER = /(\d+–\d+ \S+|\S+ Pending$)/;

const listProducts = (hasRobux) => [
  {
    deliveryType: 'api_direct',
    name: 'Robux Send',
    badge: km.robux.badge,
    badgeVariant: 'warning',
    text: hasRobux ? km.robux.direct : km.robux.outOfStock,
    Icon: HexagonIcon,
    className: 'bg-emerald-400/15 text-emerald-300',
  },
  {
    deliveryType: 'pin_stock',
    name: 'Roblox Gift Card',
    badge: km.roblox.giftCardBadge,
    badgeVariant: 'success',
    text: km.roblox.giftCardText,
    Icon: GiftIcon,
    className: 'bg-red-400/15 text-red-300',
  },
];

/**
 * Roblox has two products: Robux go to the account of the customer, where Roblox holds them back for some days, and a gift
 * card is a code that works at once. The page opens with Robux Send, but while that is out of stock, it opens with the gift
 * cards. So a customer always starts with something to buy.
 */
export default function RobloxForm({ game, initialPlayer, onConfirm }) {
  const { in_stock: hasRobux } = game.robux_send;
  const [wantsGiftCard, setWantsGiftCard] = useState(
    !hasRobux || (Boolean(initialPlayer) && !isRobux(game.slug, initialPlayer.deliveryType)),
  );
  const hasGiftCards = game.delivery_types.includes('pin_stock');
  const isGiftCard = hasGiftCards && wantsGiftCard;
  const deliveryType = isGiftCard ? 'pin_stock' : 'api_direct';
  const Form = isGiftCard ? GiftCardForm : RobuxForm;
  const isSameProduct = isRobux(game.slug, initialPlayer?.deliveryType) !== isGiftCard;

  return (
    <>
      {hasGiftCards && (
        <AnimatedBackgroundGroup>
          <div role="radiogroup" aria-label={km.roblox.product} className="grid grid-cols-2 gap-2.5 sm:gap-4">
            {listProducts(hasRobux).map(({ deliveryType: value, name, badge, badgeVariant, text, Icon, className }) => (
              <ChoiceCard
                key={value}
                name="roblox-product"
                value={value}
                isSelected={value === deliveryType}
                onSelect={() => setWantsGiftCard(value === 'pin_stock')}
                aria-labelledby={`product-${value}`}
                aria-describedby={`product-${value}-badge product-${value}-text`}
                className="gap-1.5 p-3 sm:p-4"
              >
                <span aria-hidden="true" className={`grid size-9 place-items-center rounded-xl ${className}`}>
                  <Icon className="size-5" />
                </span>
                <span id={`product-${value}`} className="font-semibold">
                  {name}
                </span>
                <Badge
                  id={`product-${value}-badge`}
                  variant={badgeVariant}
                  className="justify-start text-balance rounded-lg px-2 text-left"
                >
                  <span>
                    {badge.split(TOGETHER).map((part, index) =>
                      index % 2 ? (
                        <span key={part} className="whitespace-nowrap">
                          {part}
                        </span>
                      ) : (
                        part
                      ),
                    )}
                  </span>
                </Badge>
                <span id={`product-${value}-text`} className="text-xs text-muted-foreground">
                  {text}
                </span>
              </ChoiceCard>
            ))}
          </div>
        </AnimatedBackgroundGroup>
      )}
      <Form
        game={game}
        initialPlayer={isSameProduct ? initialPlayer : null}
        onConfirm={(player) => onConfirm({ ...player, deliveryType })}
      />
    </>
  );
}
