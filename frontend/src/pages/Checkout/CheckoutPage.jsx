import { useEffect, useState } from 'react';
import StepIndicator from '../../components/StepIndicator';
import km from '../../locales/km';
import { clearActiveOrder, loadActiveOrder, saveActiveOrder } from '../../utils/activeOrder';
import PackageStep from './PackageStep';
import PaymentStep from './PaymentStep';
import PlayerStep from './PlayerStep';
import SupportNote from './SupportNote';

export default function CheckoutPage() {
  const [order, setOrder] = useState(loadActiveOrder);
  const [step, setStep] = useState(order ? 3 : 1);
  const [game, setGame] = useState(null);
  const [player, setPlayer] = useState(null);

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [step]);

  const handlePlayerConfirmed = (confirmedGame, confirmedPlayer) => {
    setGame(confirmedGame);
    setPlayer(confirmedPlayer);
    setStep(2);
  };

  const handleOrderCreated = (created) => {
    const newOrder = {
      ...created,
      gameName: game.name,
      // Only the difference between two server times is used, because the clock of a phone can be wrong.
      localExpiresAt: Date.now() + Date.parse(created.payment.expires_at) - Date.parse(created.created_at),
    };

    saveActiveOrder(newOrder);
    setOrder(newOrder);
    setStep(3);
  };

  const handleNewOrder = () => {
    clearActiveOrder();
    setGame({ slug: order.game, name: order.gameName });
    setPlayer({ name: order.player_name, playerId: order.player_id, zoneId: order.zone_id });
    setOrder(null);
    setStep(1);
  };

  return (
    <>
      <header className="bg-indigo-700 text-white">
        <div className="mx-auto max-w-lg px-4 py-4">
          <h1 className="text-xl font-bold">TopUpKH</h1>
          <p className="text-sm text-indigo-100">{km.checkout.tagline}</p>
        </div>
      </header>
      <main className="mx-auto max-w-lg space-y-4 px-4 py-4">
        <StepIndicator steps={km.checkout.steps} current={step} />
        {step === 1 && (
          <PlayerStep initialGameSlug={game?.slug} initialPlayer={player} onConfirm={handlePlayerConfirmed} />
        )}
        {step === 2 && (
          <PackageStep
            game={game}
            player={player}
            onBack={() => setStep(1)}
            onOrderCreated={handleOrderCreated}
          />
        )}
        {step === 3 && <PaymentStep initialOrder={order} onNewOrder={handleNewOrder} />}
        {step !== 3 && <SupportNote />}
      </main>
    </>
  );
}
