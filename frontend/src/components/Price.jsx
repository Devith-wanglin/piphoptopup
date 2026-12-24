import { cn } from '@/lib/utils';
import { formatKhr, formatPrice } from '../utils/format';

/**
 * A price with the dollars big and the riel below. Screen readers get both in one piece, like on the pay button.
 */
export default function Price({ usd, khr, className }) {
  return (
    <span className={cn('tabular-nums', className)}>
      <span className="sr-only">{formatPrice(usd, khr)}</span>
      <span aria-hidden="true" className="block text-xl font-bold">
        ${usd}
      </span>
      <span aria-hidden="true" className="block text-sm opacity-75">
        {formatKhr(khr)}
      </span>
    </span>
  );
}
