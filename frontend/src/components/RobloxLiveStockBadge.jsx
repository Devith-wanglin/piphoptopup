import { Badge } from '@/components/ui/badge';
import km from '../locales/km';

const VARIANTS = { in_stock: 'success', low_stock: 'warning', out_of_stock: 'destructive' };

/**
 * The status of the Robux stock in words. Only for a live answer (`is_live`). It is no live region, because screen readers
 * would then read it again and again while the customer fills in the page.
 */
export default function RobloxLiveStockBadge({ status }) {
  return <Badge variant={VARIANTS[status]}>{km.liveStock[status]}</Badge>;
}
