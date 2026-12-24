import { ChevronDownIcon, ShieldCheckIcon, TriangleAlertIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import km from '../../../locales/km';
import AccountKinds from './AccountKinds';

/** Which accounts can get Robux. A customer has to know it before paying, because nobody can take Robux back. */
export default function EligibilityCard({ onCheck }) {
  return (
    <section
      aria-labelledby="eligibility"
      className="flex flex-col gap-3.5 rounded-2xl border border-amber-500/30 bg-amber-950/20 p-4"
    >
      <div className="flex gap-3">
        <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-amber-500/15 text-amber-300">
          <TriangleAlertIcon aria-hidden="true" className="size-5" />
        </span>
        <div className="min-w-0">
          <h3 id="eligibility" className="font-semibold text-amber-100">
            {km.robloxAccount.checkBeforeBuying}
          </h3>
          <p className="font-bold text-destructive">{km.robloxAccount.noRefund}</p>
        </div>
      </div>
      <AccountKinds />
      <details className="group/details text-sm">
        <summary className="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded-lg font-medium text-amber-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring [&::-webkit-details-marker]:hidden">
          {km.robloxAccount.readMore}
          <ChevronDownIcon aria-hidden="true" className="size-4 transition-transform group-open/details:rotate-180" />
        </summary>
        <ul className="list-disc space-y-1.5 pb-1 pl-5 text-foreground/90 marker:text-amber-400">
          {km.robloxAccount.rules.map((rule) => (
            <li key={rule}>{rule}</li>
          ))}
        </ul>
      </details>
      <Button variant="outline" size="lg" className="w-full px-4" onClick={onCheck}>
        <ShieldCheckIcon aria-hidden="true" className="text-amber-300" />
        {km.robloxAccount.checkMine}
      </Button>
    </section>
  );
}
