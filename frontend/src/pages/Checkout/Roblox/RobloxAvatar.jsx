import { UserRoundIcon } from 'lucide-react';
import { useState } from 'react';
import { cn } from '@/lib/utils';

/** Roblox has no picture for some accounts, for example while it is still drawing it. */
export default function RobloxAvatar({ url, className }) {
  const [brokenUrl, setBrokenUrl] = useState(null);
  const shape = cn('shrink-0 rounded-full bg-slate-700', className);

  return url && url !== brokenUrl ? (
    <img
      src={url}
      alt=""
      width="150"
      height="150"
      referrerPolicy="no-referrer"
      onError={() => setBrokenUrl(url)}
      className={cn(shape, 'object-cover')}
    />
  ) : (
    <span className={cn(shape, 'grid place-items-center text-slate-300')}>
      <UserRoundIcon aria-hidden="true" className="size-1/2" />
    </span>
  );
}
