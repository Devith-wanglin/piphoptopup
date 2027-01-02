import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import { Badge } from '@/components/ui/badge';
import ChoiceCard from '../../../components/ChoiceCard';
import RobloxLiveStockBadge from '../../../components/RobloxLiveStockBadge';
import km from '../../../locales/km';
import { getRouteStock, isSlower, isSoldOut, ROUTE_NAMES } from '../../../utils/robux';

/**
 * Nobody knows how many Robux there are for gamepasses, only how many one order can have. The same counts while the pool is smaller
 * than an amount that customers can still buy.
 */
const getAmount = ({ available_robux: available, max_order_robux: max, also_available: amounts = [] }) => {
  const largest = Math.max(...amounts);

  return available === null || largest > available
    ? km.robuxRoutes.maxPerOrder(Math.max(largest, max ?? 0).toLocaleString('en-US'))
    : km.robuxRoutes.available(available.toLocaleString('en-US'));
};

/**
 * The ways in which Robux reach the account. Each one says how long it takes and what the customer has to do for it.
 */
export default function RouteCards({ routes, value, stock, onChange }) {
  return (
    <section aria-labelledby="robux-route" className="flex flex-col gap-2.5">
      <h3 id="robux-route" className="font-semibold">
        {km.robuxRoutes.choose}
      </h3>
      <AnimatedBackgroundGroup>
        <div role="radiogroup" aria-labelledby="robux-route" className="flex flex-col gap-2.5">
          {routes.map((route) => {
            const { time, slowerTime, rule } = km.robuxRoutes[route];
            const routeStock = getRouteStock(stock, route);
            const isLive = Boolean(routeStock?.is_live);
            const id = `route-${route}`;

            return (
              <ChoiceCard
                key={route}
                name="robux-route"
                value={route}
                isSelected={route === value}
                onSelect={() => onChange(route)}
                aria-labelledby={id}
                aria-describedby={`${id}-time ${id}-rule${isLive ? ` ${id}-stock` : ''}`}
                className="gap-1.5 p-3 sm:p-4"
              >
                <span id={id} className="pr-6 font-semibold">
                  {ROUTE_NAMES[route]}
                </span>
                <Badge
                  id={`${id}-time`}
                  variant={isSoldOut(routeStock) ? 'outline' : 'success'}
                  className="self-start rounded-lg px-2 text-left"
                >
                  {isSlower(routeStock) ? slowerTime : time}
                </Badge>
                <span id={`${id}-rule`} className="text-xs text-muted-foreground">
                  {rule}
                </span>
                {isLive && (
                  <span id={`${id}-stock`} className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
                    <RobloxLiveStockBadge status={routeStock.status} />{' '}
                    {!isSoldOut(routeStock) && <span className="tabular-nums">{getAmount(routeStock)}</span>}
                  </span>
                )}
              </ChoiceCard>
            );
          })}
        </div>
      </AnimatedBackgroundGroup>
    </section>
  );
}
