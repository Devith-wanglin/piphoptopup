import { InfoIcon } from 'lucide-react';
import km from '../../../locales/km';
import { ROUTE_NAMES } from '../../../utils/robux';
import Steps from './Steps';

/** How a customer gets Robux by Group Payout or by Gamepass, before there is anything to fill in. */
export default function RouteGuide({ route }) {
  const { steps, wait } = km.robuxRoutes[route];

  return (
    <section
      aria-labelledby="route-guide"
      className="flex flex-col gap-3.5 rounded-2xl border border-amber-500/30 bg-amber-950/20 p-4"
    >
      <h3 id="route-guide" className="flex items-center gap-2 font-semibold text-amber-100">
        <InfoIcon aria-hidden="true" className="size-5 shrink-0 text-amber-300" />
        {km.robuxRoutes.howItWorks(ROUTE_NAMES[route])}
      </h3>
      <Steps steps={steps} />
      <p className="text-sm font-semibold text-amber-200">{wait}</p>
    </section>
  );
}
