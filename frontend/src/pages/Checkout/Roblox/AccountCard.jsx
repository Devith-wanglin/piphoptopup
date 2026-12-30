import { CheckIcon } from 'lucide-react';
import { useId } from 'react';
import { Badge } from '@/components/ui/badge';
import km from '../../../locales/km';
import { formatAccountAge } from '../../../utils/robux';
import RobloxAvatar from './RobloxAvatar';

/**
 * The account that the customer has to recognize. Roblox does not tell us whether it is a Kids, Select or unchecked
 * account, so the last line asks the customer to look. That only counts for Instant Transfer.
 */
export default function AccountCard({ account, isInstant, ref }) {
  const badgeId = useId();
  const details = [
    ['User ID', account.userId],
    [km.robloxAccount.age, formatAccountAge(account)],
  ];

  return (
    <div
      ref={ref}
      role="group"
      aria-labelledby={badgeId}
      tabIndex={-1}
      className="flex animate-rise flex-col gap-3 rounded-2xl border border-success/40 bg-success/10 p-4 focus:outline-none"
    >
      <div className="flex items-center gap-4">
        <RobloxAvatar url={account.avatarUrl} className="size-20 ring-2 ring-emerald-400/60" />
        <div className="min-w-0">
          <p className="break-words text-lg font-bold">{account.name}</p>
          <p className="break-words font-medium text-emerald-300">@{account.playerId}</p>
          <dl className="mt-1 flex flex-wrap gap-x-4 text-sm">
            {details.map(([label, value]) => (
              <div key={label} className="flex gap-1.5">
                <dt className="text-muted-foreground">{label}</dt>
                <dd className="font-medium tabular-nums">{value}</dd>
              </div>
            ))}
          </dl>
        </div>
      </div>
      <Badge id={badgeId} variant="success" className="justify-start rounded-lg py-1 text-sm">
        <CheckIcon aria-hidden="true" strokeWidth={3} />
        <span className="text-balance">{isInstant ? km.robloxAccount.valid : km.robloxAccount.found}</span>
      </Badge>
      {isInstant && <p className="text-xs text-muted-foreground">{km.robloxAccount.kindUnknown}</p>}
    </div>
  );
}
