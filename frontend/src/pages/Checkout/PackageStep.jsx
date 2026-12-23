import { useCallback, useState } from 'react';
import { createOrder } from '../../api/orders';
import { listPackages } from '../../api/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import PackageCard from '../../components/PackageCard';
import Spinner from '../../components/Spinner';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatPrice } from '../../utils/format';
import { formatPlayerId } from '../../utils/playerId';

export default function PackageStep({ game, player, onBack, onOrderCreated }) {
  const loadPackages = useCallback(() => listPackages(game.slug), [game.slug]);
  const { data, error: listError, isLoading, reload } = useFetch(loadPackages);
  const [selectedId, setSelectedId] = useState(null);
  const [orderError, setOrderError] = useState(null);
  const [isCreating, setIsCreating] = useState(false);

  const selected = data?.packages.find(({ id }) => id === selectedId);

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
    <div className="space-y-4">
      <div className="flex items-center justify-between gap-3 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
        <div className="min-w-0">
          <p className="truncate font-semibold">{player.name}</p>
          <p className="text-sm text-slate-500">{game.name}</p>
          {player.playerId !== player.name && (
            <p className="text-sm text-slate-500">{formatPlayerId(player.playerId, player.zoneId)}</p>
          )}
        </div>
        <button
          type="button"
          disabled={isCreating}
          onClick={onBack}
          className="shrink-0 rounded-lg px-3 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-50"
        >
          {km.packages.changePlayer}
        </button>
      </div>

      <h2 className="text-lg font-bold">{km.packages.choose}</h2>
      {isLoading && (
        <p role="status" className="flex items-center gap-2 text-slate-500">
          <Spinner /> {km.packages.loading}
        </p>
      )}
      {listError && (
        <Alert>
          <p>{getErrorMessage(listError)}</p>
          <Button variant="secondary" onClick={reload}>
            {km.common.tryAgain}
          </Button>
        </Alert>
      )}
      {data?.packages.length === 0 && <p className="text-slate-500">{km.packages.none}</p>}
      {data && (
        <div role="radiogroup" aria-label={km.fields.package} className="grid grid-cols-2 gap-3">
          {data.packages.map((pkg) => (
            <PackageCard
              key={pkg.id}
              pkg={pkg}
              isSelected={pkg.id === selectedId}
              disabled={isCreating}
              onSelect={setSelectedId}
            />
          ))}
        </div>
      )}

      {(selected || orderError) && (
        <div className="sticky bottom-0 -mx-4 space-y-3 border-t border-slate-200 bg-white p-4">
          {orderError && <Alert>{getErrorMessage(orderError)}</Alert>}
          {selected && (
            <Button isLoading={isCreating} onClick={handleCreateOrder}>
              {isCreating
                ? km.packages.creatingOrder
                : km.packages.pay(formatPrice(selected.sell_price_usd, selected.sell_price_khr))}
            </Button>
          )}
        </div>
      )}
    </div>
  );
}
