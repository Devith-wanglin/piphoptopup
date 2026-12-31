import { ArrowLeftIcon, TriangleAlertIcon } from 'lucide-react';
import { useCallback, useRef, useState } from 'react';
import { AnimatedBackgroundGroup } from '@/components/ui/animated-background';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { createOrder } from '../../api/orders';
import { listPackages } from '../../api/packages';
import PackageCard from '../../components/PackageCard';
import RobloxLiveStockBadge from '../../components/RobloxLiveStockBadge';
import useFetch from '../../hooks/useFetch';
import useRobloxLiveStock from '../../hooks/useRobloxLiveStock';
import km from '../../locales/km';
import { formatKhr } from '../../utils/format';
import { formatPlayerId } from '../../utils/playerId';
import {
  GAMEPASS,
  getRobuxAmount,
  getRobuxRoute,
  getRouteStock,
  INSTANT,
  isRobux,
  isSoldOut,
  needsTwoStep,
  parseGamepassId,
} from '../../utils/robux';
import CtaButton from './CtaButton';
import ErrorAlert from './ErrorAlert';
import GameEmblem from './GameEmblem';
import PaymentMethodPicker from './PaymentMethodPicker';
import GamepassForm from './Roblox/GamepassForm';
import RobloxAvatar from './Roblox/RobloxAvatar';
import RobuxNotice from './RobuxNotice';

const SKELETON_CARDS = ['a', 'b', 'c', 'd', 'e', 'f'];

/** 32 random hex digits. Not crypto.randomUUID(), which browsers only have on https and localhost. */
const createIdempotencyKey = () =>
  Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');

export default function PackageStep({ game, player, onBack, onOrderCreated }) {
  const loadPackages = useCallback(() => listPackages(game.slug), [game.slug]);
  const { data, error: listError, isLoading, reload } = useFetch(loadPackages);
  const [selectedId, setSelectedId] = useState(null);
  const [chosenMethod, setChosenMethod] = useState(null);
  const [orderError, setOrderError] = useState(null);
  const [isCreating, setIsCreating] = useState(false);
  const [gamepassText, setGamepassText] = useState('');
  const [hasGamepassError, setHasGamepassError] = useState(false);
  const gamepassRef = useRef(null);
  // What the customer tried to order last, and its key. When the answer got lost, the next try with the same key gets the
  // order that already exists.
  const lastTry = useRef(null);

  // Roblox has two products, and Robux have three routes. The customer has already chosen.
  const wantsRobux = isRobux(game.slug, player.deliveryType);
  const route = wantsRobux ? (player.robuxRoute ?? INSTANT) : undefined;
  const needsGamepass = route === GAMEPASS;
  const packages = data?.packages.filter(
    (pkg) => isRobux(game.slug, pkg.delivery_type) === wantsRobux && (!wantsRobux || getRobuxRoute(pkg.sku) === route),
  );
  const selected = packages?.find(({ id }) => id === selectedId);
  // The server leaves out what is not set up. A server without this list only knows the Bakong KHQR.
  const paymentMethods = data?.payment_methods ?? ['bakong_khqr'];
  const paymentMethod = paymentMethods.includes(chosenMethod) ? chosenMethod : paymentMethods[0];
  const { stock: allStock } = useRobloxLiveStock(wantsRobux);
  const stock = getRouteStock(allStock, route);
  // Only a live number may stop a sale. The server checks the stock of every order anyway.
  const maxRobux = Math.min(
    stock?.is_live ? (stock.max_order_robux ?? stock.available_robux ?? Infinity) : Infinity,
    player.maxRobux ?? Infinity,
  );
  const isOutOfStock = ({ sku }) => wantsRobux && (isSoldOut(stock) || getRobuxAmount(sku) > maxRobux);
  const isSelectedGone = Boolean(selected) && isOutOfStock(selected);
  // The notice above the packages is out of sight when a customer has scrolled down to the big ones.
  const isTwoStepNeeded = wantsRobux && Boolean(selected) && needsTwoStep(selected.sku);

  // The order is created by this click and not when the payment step appears, because React may run effects twice.
  const handleCreateOrder = async () => {
    const gamepassId = needsGamepass ? parseGamepassId(gamepassText) : null;
    setOrderError(null);
    setHasGamepassError(needsGamepass && !gamepassId);
    if (needsGamepass && !gamepassId) {
      gamepassRef.current.focus();
      return;
    }

    setIsCreating(true);
    const purchase = [selected.id, paymentMethod, gamepassId].join();
    if (lastTry.current?.purchase !== purchase) {
      lastTry.current = { purchase, key: createIdempotencyKey() };
    }
    try {
      const order = await createOrder(
        {
          game: game.slug,
          package_id: selected.id,
          player_id: player.playerId,
          payment_method: paymentMethod,
          ...(player.zoneId && { zone_id: player.zoneId }),
          ...(player.ageVerified && { age_verified: true }),
          ...(gamepassId && { gamepass_id: gamepassId }),
        },
        lastTry.current.key,
      );
      onOrderCreated(order);
    } catch (error) {
      setOrderError(error);
      setIsCreating(false);
      if (error.code === 'PACKAGE_NOT_FOUND') {
        reload();
      }
      if (error.code === 'IDEMPOTENCY_KEY_REUSED') {
        lastTry.current = null;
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
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
          <h2 className="text-lg font-semibold">{km.packages.choose}</h2>
          {stock?.is_live && <RobloxLiveStockBadge status={stock.status} />}
        </div>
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
      {wantsRobux && packages?.length > 0 && <RobuxNotice username={player.playerId} route={route} />}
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
                isOutOfStock={isOutOfStock(pkg)}
                disabled={isCreating}
                onSelect={setSelectedId}
              />
            ))}
          </div>
        </AnimatedBackgroundGroup>
      )}
      {needsGamepass && selected && (
        <GamepassForm
          ref={gamepassRef}
          pkg={selected}
          value={gamepassText}
          hasError={hasGamepassError}
          disabled={isCreating}
          onChange={(text) => {
            setGamepassText(text);
            setHasGamepassError(false);
          }}
        />
      )}
      {packages?.length > 0 && (
        <PaymentMethodPicker
          methods={paymentMethods}
          value={paymentMethod}
          disabled={isCreating}
          onChange={setChosenMethod}
        />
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
            <>
              <p className="text-center font-semibold tabular-nums">
                {km.packages.total(selected.sell_price_usd, formatKhr(selected.sell_price_khr))}
              </p>
              <CtaButton
                isLoading={isCreating}
                disabled={isSelectedGone}
                aria-describedby={isTwoStepNeeded ? 'two-step' : undefined}
                onClick={handleCreateOrder}
              >
                {isCreating && km.packages.creatingOrder}
                {!isCreating && isSelectedGone && km.liveStock.out_of_stock}
                {!isCreating && !isSelectedGone && km.packages.pay}
              </CtaButton>
            </>
          )}
        </div>
      )}
    </div>
  );
}
