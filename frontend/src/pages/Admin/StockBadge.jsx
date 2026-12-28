import { Badge } from '@/components/ui/badge';
import { getStockStatus } from '../../utils/stock';

const VARIANTS = {
  IN_STOCK: 'success',
  LOW_STOCK: 'warning',
  OUT_OF_STOCK: 'destructive',
  UNKNOWN: 'secondary',
  API_ERROR: 'outline',
};

export default function StockBadge({ status }) {
  return (
    <Badge variant={VARIANTS[status] ?? 'secondary'} className="whitespace-nowrap">
      {getStockStatus(status)}
    </Badge>
  );
}
