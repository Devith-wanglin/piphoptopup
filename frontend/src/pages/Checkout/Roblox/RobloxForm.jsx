import { GiftIcon, HexagonIcon } from 'lucide-react';
import { useState } from 'react';
import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import ChoiceCard from '../../../components/ChoiceCard';
import km from '../../../locales/km';
import { isRobux } from '../../../utils/robux';
import GiftCardForm from './GiftCardForm';
import RobuxForm from './RobuxForm';

const listProducts = (hasRobux) => [
  {
    deliveryType: 'api_direct',
    name: 'Robux Send',
    text: hasRobux ? km.robux.direct : km.robux.outOfStock,
    Icon: HexagonIcon,
    className: 'bg-emerald-400/15 text-emerald-300',
  },
  {
    deliveryType: 'pin_stock',
    name: 'Roblox Gift Card',
    text: km.roblox.giftCardText,
    Icon: GiftIcon,
    className: 'bg-red-400/15 text-red-300',
  },
];

/**
 * Roblox has two products: Robux go to the account of the customer, and a gift card is a code. The page opens with Robux
 * Send, but while that is out of stock, it opens with the gift cards. So a customer always starts with something to buy.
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
            {listProducts(hasRobux).map(({ deliveryType: value, name, text, Icon, className }) => (
              <ChoiceCard
                key={value}
                name="roblox-product"
                value={value}
                isSelected={value === deliveryType}
                onSelect={() => setWantsGiftCard(value === 'pin_stock')}
                aria-labelledby={`product-${value}`}
                aria-describedby={`product-${value}-text`}
                className="gap-1.5 p-3 sm:p-4"
              >
                <span aria-hidden="true" className={`grid size-9 place-items-center rounded-xl ${className}`}>
                  <Icon className="size-5" />
                </span>
                <span id={`product-${value}`} className="font-semibold">
                  {name}
                </span>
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
