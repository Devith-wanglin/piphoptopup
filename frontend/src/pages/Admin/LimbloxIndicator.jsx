import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import RobloxLiveStockBadge from '../../components/RobloxLiveStockBadge';
import kmAdmin from '../../locales/kmAdmin';

/**
 * The Robux that LimbLox has now. A number that is not live says so, instead of looking like a normal status.
 */
export default function LimbloxIndicator({ stock, className }) {
  return (
    <div className={cn('flex flex-wrap items-center gap-x-2 text-xs', className)}>
      <p>
        <span className="font-semibold">LimbLox</span>{' '}
        <span className="tabular-nums">{stock?.updated_at ? stock.available_robux.toLocaleString('en-US') : '–'} Robux</span>
      </p>
      {stock?.is_live ? (
        <RobloxLiveStockBadge status={stock.status} />
      ) : (
        <Badge variant="outline">{kmAdmin.stock.notLive}</Badge>
      )}
    </div>
  );
}
