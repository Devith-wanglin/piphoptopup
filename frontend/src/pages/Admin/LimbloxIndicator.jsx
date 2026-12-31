import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import RobloxLiveStockBadge from '../../components/RobloxLiveStockBadge';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';

/**
 * The Robux that LimbLox can send at once, and when that was checked. A number that is not live says so, instead of
 * looking like a normal status.
 */
export default function LimbloxIndicator({ stock, className }) {
  const updatedAt = formatKhTime(stock?.updated_at);

  return (
    <div className={cn('flex flex-wrap items-center gap-x-2 text-xs', className)}>
      <p>
        <span className="font-semibold">LimbLox</span>{' '}
        <span className="tabular-nums">{updatedAt ? stock.available_robux.toLocaleString('en-US') : '–'} Robux</span>
      </p>
      <p className="flex items-center gap-x-2">
        {stock?.is_live ? (
          // Customers may still buy some amounts from GameCore, but this is the number of LimbLox.
          <RobloxLiveStockBadge status={stock.available_robux === 0 ? 'out_of_stock' : stock.status} />
        ) : (
          <Badge variant="outline">{kmAdmin.stock.notLive}</Badge>
        )}
        {updatedAt && (
          <time dateTime={stock.updated_at} title={updatedAt} className="whitespace-nowrap tabular-nums text-muted-foreground">
            {kmAdmin.stock.clock(updatedAt.slice(11))}
          </time>
        )}
      </p>
    </div>
  );
}
