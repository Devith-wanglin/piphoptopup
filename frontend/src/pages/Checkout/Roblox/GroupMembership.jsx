import { CheckIcon, ExternalLinkIcon, HourglassIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import km from '../../../locales/km';
import { formatKhDate } from '../../../utils/format';
import ErrorAlert from '../ErrorAlert';

/**
 * Whether a group can send Robux to this account now. When not, nobody pays yet: the customer reads which groups to join
 * and when to come back.
 */
export default function GroupMembership({ membership }) {
  const { groups, error, isLoading, reload } = membership;

  if (error) {
    return <ErrorAlert error={error} onRetry={reload} />;
  }
  if (isLoading) {
    return (
      <p role="status" className="flex items-center gap-2 text-sm text-muted-foreground">
        <Spinner aria-hidden="true" /> {km.robuxGroup.checking}
      </p>
    );
  }
  if (!groups) {
    return null;
  }
  if (groups.can_receive) {
    return (
      <p role="status" className="flex items-center gap-2 rounded-2xl border border-success/40 bg-success/10 p-4 font-semibold text-emerald-300">
        <CheckIcon aria-hidden="true" strokeWidth={3} className="size-5 shrink-0" />
        {km.robuxGroup.canReceive}
      </p>
    );
  }

  return (
    <section aria-labelledby="not-in-group" className="flex flex-col gap-3 rounded-2xl border border-amber-500/30 bg-amber-950/20 p-4 text-sm">
      <h3 id="not-in-group" role="status" className="flex items-center gap-2 text-base font-semibold text-amber-100">
        <HourglassIcon aria-hidden="true" className="size-5 shrink-0 text-amber-300" />
        {groups.waiting.length > 0 ? km.robuxGroup.stillWaiting : km.robuxGroup.notYet}
      </h3>
      {groups.waiting.length > 0 && (
        <ul className="space-y-1">
          {groups.waiting.map(({ name, eligible_at: eligibleAt }) => (
            <li key={name} className="break-words">
              {km.robuxGroup.ready(name, formatKhDate(eligibleAt))}
            </li>
          ))}
        </ul>
      )}
      {groups.to_join.length > 0 && (
        <>
          <p>{km.robuxGroup.join}</p>
          <ul className="space-y-2">
            {groups.to_join.map(({ name, url, wait_days: days, eligible_at: eligibleAt }) => (
              <li key={url} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-white/10 bg-white/[0.04] p-3">
                <span className="min-w-0 break-words">
                  <span className="block font-semibold">{name}</span>
                  <span className="text-muted-foreground">{km.robuxGroup.comeBack(days, formatKhDate(eligibleAt))}</span>
                </span>
                <Button asChild variant="outline" size="md" className="px-3">
                  <a href={url} target="_blank" rel="noreferrer">
                    {km.robuxGroup.open} <span className="sr-only">{name}</span>
                    <ExternalLinkIcon aria-hidden="true" />
                  </a>
                </Button>
              </li>
            ))}
          </ul>
        </>
      )}
      <p className="font-semibold text-amber-200">{km.robuxGroup.dontPay}</p>
    </section>
  );
}
