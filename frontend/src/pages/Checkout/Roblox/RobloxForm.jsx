import { GiftIcon, HexagonIcon } from 'lucide-react';
import { useState } from 'react';
import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import { Badge } from '@/components/ui/badge';
import ChoiceCard from '../../../components/ChoiceCard';
import useRobloxLiveStock from '../../../hooks/useRobloxLiveStock';
import km from '../../../locales/km';
import { GAMEPASS, getRouteStock, GROUP, INSTANT, isRobux, isSlower, isSoldOut, ROBUX_ROUTES } from '../../../utils/robux';
import GiftCardForm from './GiftCardForm';
import RobuxForm from './RobuxForm';
import RouteCards from './RouteCards';

// On a phone, the badges break into lines. "1–2 minutes" could then read like "2 minutes",
// and "not stuck in Pending" like "stuck in Pending".
const TOGETHER = /(\d+–\d+ \S+|\S+ Pending$)/;

// Instant Transfer takes seconds, and a gamepass has no wait before the payment. For a group, most customers have to wait first.
const BEST_FIRST = [INSTANT, GAMEPASS, GROUP];

const listProducts = (hasRobux, hasInstant, isInstantSlower) => [
  {
    deliveryType: 'api_direct',
    name: 'Robux Send',
    // The usual badge promises seconds. That is wrong while Robux only arrive in a slower way.
    badge:
      (isInstantSlower && km.robuxRoutes[INSTANT].slowerTime) ||
      (hasInstant || !hasRobux ? km.robux.badge : km.robuxRoutes.badge),
    badgeVariant: 'warning',
    text:
      (!hasRobux && km.robux.outOfStock) ||
      (isInstantSlower && km.robux.directMinutes) ||
      (hasInstant ? km.robux.direct : km.robuxRoutes.text),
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
  // A server without this list only knows Instant Transfer.
  const offered = game.robux_send.routes ?? (game.robux_send.in_stock ? [INSTANT] : []);
  const routes = ROBUX_ROUTES.filter((route) => offered.includes(route));
  const isOnSale = routes.length > 0;
  const { stock } = useRobloxLiveStock(isOnSale);
  const [firstStock, setFirstStock] = useState(null);
  const [chosenRoute, setChosenRoute] = useState(initialPlayer?.robuxRoute);

  // The page chooses a route with the first number that it gets. A later number must not change the form under the customer.
  if (stock && !firstStock) {
    setFirstStock(stock);
  }

  const bestRoute = BEST_FIRST.find((value) => routes.includes(value) && !isSoldOut(getRouteStock(firstStock, value)));
  const route = (routes.includes(chosenRoute) && chosenRoute) || bestRoute || routes[0] || INSTANT;
  const isOpen = (value) => routes.includes(value) && !isSoldOut(getRouteStock(stock, value));
  const [wantsGiftCard, setWantsGiftCard] = useState(
    !isOnSale || (Boolean(initialPlayer) && !isRobux(game.slug, initialPlayer.deliveryType)),
  );
  const hasGiftCards = game.delivery_types.includes('pin_stock');
  const isGiftCard = hasGiftCards && wantsGiftCard;
  const deliveryType = isGiftCard ? 'pin_stock' : 'api_direct';
  const products = listProducts(
    routes.some(isOpen),
    isOpen(INSTANT),
    isOpen(INSTANT) && isSlower(getRouteStock(stock, INSTANT)),
  );
  const isSameProduct = isRobux(game.slug, initialPlayer?.deliveryType) !== isGiftCard;
  const formProps = {
    game,
    initialPlayer: isSameProduct ? initialPlayer : null,
    onConfirm: (player) => onConfirm({ ...player, deliveryType }),
  };

  return (
    <>
      {hasGiftCards && (
        <AnimatedBackgroundGroup>
          <div role="radiogroup" aria-label={km.roblox.product} className="grid grid-cols-2 gap-2.5 sm:gap-4">
            {products.map(({ deliveryType: value, name, badge, badgeVariant, text, Icon, className }) => (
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
      {!isGiftCard && routes.length > 1 && (
        <RouteCards routes={routes} value={route} stock={stock} onChange={setChosenRoute} />
      )}
      {isGiftCard ? <GiftCardForm {...formProps} /> : <RobuxForm {...formProps} route={route} isInStock={isOpen(route)} />}
    </>
  );
}
