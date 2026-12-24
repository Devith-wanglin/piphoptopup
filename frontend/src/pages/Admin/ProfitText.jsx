import kmAdmin from '../../locales/kmAdmin';
import { formatUsd } from '../../utils/format';

/**
 * Profit per sale and its share of the price, or "-" while the prices are incomplete.
 */
export default function ProfitText({ price, cost }) {
  const profit = Number(price) - Number(cost);

  if (!(Number(price) > 0) || cost === '' || Number.isNaN(profit)) {
    return '-';
  }

  const text = `${formatUsd(profit)} (${((profit / price) * 100).toFixed(1)}%)`;

  return profit < 0 ? (
    <span className="font-semibold text-red-700">
      {text} {kmAdmin.packages.loss}
    </span>
  ) : (
    text
  );
}
