import { useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { Card } from '@/components/ui/card';
import { TransitionPanel } from '@/components/ui/transition-panel';
import StepIndicator from '../../components/StepIndicator';
import km from '../../locales/km';
import { clearActiveOrder, loadActiveOrder, saveActiveOrder } from '../../utils/activeOrder';
import AmbientBackground from './AmbientBackground';
import PackageStep from './PackageStep';
import PaymentStep from './PaymentStep';
import PlayerStep from './PlayerStep';
import StorefrontHeader from './StorefrontHeader';
import SupportNote from './SupportNote';
import TrustStrip from './TrustStrip';

/** An open order is always shown first. Step 2 needs the player, who is gone after a reload. */
const getStep = ({ order, player, isOnPackages }) => {
  if (order) {
    return 3;
  }

  return player && isOnPackages ? 2 : 1;
};

export default function CheckoutPage() {
  const [order, setOrder] = useState(loadActiveOrder);
  const [game, setGame] = useState(null);
  const [player, setPlayer] = useState(null);
  // Step 2 has its own entry in the history of the browser, so the back button of a phone leads to step 1 and not away.
  const navigate = useNavigate();
  const isOnPackages = useLocation().state?.step === 2;
  const step = getStep({ order, player, isOnPackages });
  // A new KHQR for an expired order comes on the same step.
  const view = order?.public_token ?? step;
  const stepRef = useRef(null);
  const shownView = useRef(view);

  // The button that opened the new step is gone. Keyboards and screen readers continue at the start of the step.
  useEffect(() => {
    window.scrollTo(0, 0);
    if (shownView.current !== view) {
      shownView.current = view;
      stepRef.current.focus({ preventScroll: true });
    }
  }, [view]);

  const handlePlayerConfirmed = (confirmedGame, confirmedPlayer) => {
    setGame(confirmedGame);
    setPlayer(confirmedPlayer);
    navigate('.', { state: { step: 2 }, replace: isOnPackages });
  };

  const handleOrderCreated = (created) => {
    const newOrder = {
      ...created,
      gameName: order?.gameName ?? game.name,
      // Only the difference between two server times is used, because the clock of a phone can be wrong.
      localExpiresAt: Date.now() + Date.parse(created.payment.expires_at) - Date.parse(created.answered_at),
    };

    saveActiveOrder(newOrder);
    setOrder(newOrder);
    navigate('.', { state: null, replace: true });
  };

  const handleNewOrder = () => {
    clearActiveOrder();
    setGame({ slug: order.game, name: order.gameName });
    setPlayer({
      name: order.player_name,
      playerId: order.player_id,
      zoneId: order.zone_id,
      deliveryType: order.delivery_type,
      robuxRoute: order.robux_route,
    });
    setOrder(null);
  };

  return (
    // `dark` turns on the colors of the storefront (index.css). A step comes in from the side, so the page is cut off there.
    <div className="dark relative isolate min-h-screen overflow-x-clip bg-background text-foreground">
      <meta name="theme-color" content="#08090d" />
      <AmbientBackground />
      <StorefrontHeader isCompact={step === 3} />
      <main className="mx-auto flex max-w-2xl flex-col gap-6 px-4 pb-10 pt-4 sm:pt-8">
        <Card className="overflow-clip">
          <div className={`border-b border-white/10 px-4 pb-4 pt-5 sm:px-6 ${step === 3 ? 'max-sm:py-3' : ''}`}>
            <StepIndicator steps={km.checkout.steps} current={step} isCompact={step === 3} />
          </div>
          <section
            ref={stepRef}
            tabIndex={-1}
            aria-label={km.checkout.steps[step - 1]}
            className="p-4 focus:outline-none sm:p-6"
          >
            <TransitionPanel activeIndex={step}>
              {step === 1 && (
                <PlayerStep initialGameSlug={game?.slug} initialPlayer={player} onConfirm={handlePlayerConfirmed} />
              )}
              {step === 2 && (
                <PackageStep
                  game={game}
                  player={player}
                  onBack={() => navigate(-1)}
                  onOrderCreated={handleOrderCreated}
                />
              )}
              {step === 3 && (
                <PaymentStep
                  key={order.public_token}
                  initialOrder={order}
                  onNewOrder={handleNewOrder}
                  onRenewed={handleOrderCreated}
                />
              )}
            </TransitionPanel>
          </section>
        </Card>
        {step !== 3 && <SupportNote />}
        <TrustStrip />
      </main>
    </div>
  );
}
