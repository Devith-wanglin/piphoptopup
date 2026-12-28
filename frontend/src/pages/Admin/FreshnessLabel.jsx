import { Badge } from '@/components/ui/badge';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';

/**
 * How old the last good answer of a supplier is.
 */
export default function FreshnessLabel({ observedAt, isStale }) {
  if (!observedAt) {
    return <Badge variant="outline">{kmAdmin.stock.neverChecked}</Badge>;
  }

  return (
    <span className="inline-flex flex-wrap items-center gap-x-2 gap-y-1">
      <time dateTime={observedAt} className="whitespace-nowrap">
        {formatKhTime(observedAt)}
      </time>
      <Badge variant={isStale ? 'warning' : 'success'}>{isStale ? kmAdmin.stock.stale : kmAdmin.stock.fresh}</Badge>
    </span>
  );
}
