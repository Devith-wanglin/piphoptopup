import { ArrowLeftIcon, TriangleAlertIcon } from 'lucide-react';
import { useCallback, useState } from 'react';
import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { createOrder } from '../../api/orders';
import { listPackages } from '../../api/packages';
import PackageCard from '../../components/PackageCard';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import { formatPrice } from '../../utils/format';
import { formatPlayerId } from '../../utils/playerId';
import { isRobux, needsTwoStep } from '../../utils/robux';
import CtaButton from './CtaButton';
import ErrorAlert from './ErrorAlert';
import GameEmblem from './GameEmblem';
import RobloxAvatar from './Roblox/RobloxAvatar';
import RobuxNotice from './RobuxNotice';

const SKELETON_CARDS = ['a', 'b', 'c', 'd', 'e', 'f'];

export default function PackageStep({ game, player, onBack, onOrderCreated }) {
  const loadPackages = useCallback(() => listPackages(game.slug), [game.slug]);
  const { data, error: listError, isLoading, reload } = useFetch(loadPackages);
  const [selectedId, setSelectedId] = useState(null);
  const [orderError, setOrderError] = useState(null);
  const [isCreating, setIsCreating] = useState(false);

  // Roblox has two products, and the customer has already chosen one of them.
  const wantsRobux = isRobux(game.slug, player.deliveryType);
  const packages = data?.packages.filter((pkg) => isRobux(game.slug, pkg.delivery_type) === wantsRobux);
  const selected = packages?.find(({ id }) => id === selectedId);
  // The notice above the packages is out of sight when a customer has scrolled down to the big ones.
  const isTwoStepNeeded = wantsRobux && Boolean(selected) && needsTwoStep(selected.sku);

  // The order is created by this click and not when the payment step appears, because React may run effects twice.
  const handleCreateOrder = async () => {
    setIsCreating(true);
    setOrderError(null);
    try {
      const order = await createOrder({
        game: game.slug,
        package_id: selected.id,
        player_id: player.playerId,
        ...(player.zoneId && { zone_id: player.zoneId }),
        ...(player.ageVerified && { age_verified: true }),
      });
      onOrderCreated(order);
    } catch (error) {
      setOrderError(error);
      setIsCreating(false);
      if (error.code === 'PACKAGE_NOT_FOUND') {
        reload();
      }
    }
  };

  return (
    <div className="flex flex-col gap-4 sm:gap-5">
      <div className="flex items-center gap-3 rounded-2xl border border-white/10 bg-white/[0.04] p-3">
        {wantsRobux ? (
          <RobloxAvatar url={player.avatarUrl} className="size-11" />
        ) : (
          <GameEmblem slug={game.slug} className="size-11 shrink-0" />
        )}
        <div className="min-w-0 text-sm">
          <p className="truncate text-base font-semibold">{player.name}</p>
          <p className="flex flex-wrap gap-x-3 text-muted-foreground">
            <span>{game.name}</span>
            {player.playerId !== player.name && (
              <span className="tabular-nums">{formatPlayerId(player.playerId, player.zoneId)}</span>
            )}
          </p>
        </div>
      </div>

      <div className="flex items-center justify-between gap-3">
        <h2 className="text-lg font-semibold">{km.packages.choose}</h2>
        <Button variant="outline" size="md" disabled={isCreating} onClick={onBack} className="px-3 text-sm">
          <ArrowLeftIcon aria-hidden="true" />
          {km.packages.changePlayer}
        </Button>
      </div>
      {isLoading && (
        <div role="status" className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 sm:gap-4">
          <span className="sr-only">{km.packages.loading}</span>
          {SKELETON_CARDS.map((card) => (
            <Skeleton key={card} className="h-52 rounded-2xl" />
          ))}
        </div>
      )}
      {listError && <ErrorAlert error={listError} onRetry={reload} />}
      {packages?.length === 0 && <p className="text-muted-foreground">{km.packages.none}</p>}
      {wantsRobux && packages?.length > 0 && <RobuxNotice username={player.playerId} />}
      {packages && (
        <AnimatedBackgroundGroup>
          <div
            role="radiogroup"
            aria-label={km.fields.package}
            className="grid animate-rise grid-cols-2 gap-2.5 sm:grid-cols-3 sm:gap-4"
          >
            {packages.map((pkg) => (
              <PackageCard
                key={pkg.id}
                pkg={pkg}
                isSelected={pkg.id === selectedId}
                disabled={isCreating}
                onSelect={setSelectedId}
              />
            ))}
          </div>
        </AnimatedBackgroundGroup>
      )}

      {(selected || orderError) && (
        <div className="sticky bottom-0 z-20 -mx-4 -mb-4 space-y-3 border-t border-white/10 bg-card p-4 sm:-mx-6 sm:-mb-6 sm:px-6">
          {orderError && <ErrorAlert error={orderError} />}
          {isTwoStepNeeded && (
            <Alert id="two-step" role="note" variant="warning">
              <TriangleAlertIcon aria-hidden="true" />
              <AlertDescription>{km.robux.twoStep}</AlertDescription>
            </Alert>
          )}
          {selected && (
            <CtaButton
              isLoading={isCreating}
              aria-describedby={isTwoStepNeeded ? 'two-step' : undefined}
              onClick={handleCreateOrder}
            >
              {isCreating
                ? km.packages.creatingOrder
                : km.packages.pay(formatPrice(selected.sell_price_usd, selected.sell_price_khr))}
            </CtaButton>
          )}
        </div>
      )}
    </div>
  );
}
