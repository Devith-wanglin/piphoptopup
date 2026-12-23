import km from '../locales/km';
import { formatPrice } from '../utils/format';
import { translate } from '../utils/translate';

export default function PackageCard({ pkg, isSelected, disabled, onSelect }) {
  return (
    <label
      className={`relative flex cursor-pointer flex-col gap-1 rounded-2xl border-2 p-3 transition focus-within:ring-2 focus-within:ring-indigo-400 ${isSelected ? 'border-indigo-600 bg-indigo-50' : 'border-slate-200 bg-white hover:border-indigo-300'}`}
    >
      <input
        type="radio"
        name="package"
        value={pkg.id}
        checked={isSelected}
        disabled={disabled}
        onChange={() => onSelect(pkg.id)}
        // Keeps the card that a keyboard user reaches above the bar with the pay button.
        className="sr-only scroll-mb-64"
      />
      <span className="font-semibold">{translate(pkg.name)}</span>
      <span className="text-sm font-medium text-indigo-700">
        {formatPrice(pkg.sell_price_usd, pkg.sell_price_khr)}
      </span>
      {pkg.badge_note && (
        <span className="self-start rounded-md bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900">
          {translate(pkg.badge_note)}
        </span>
      )}
      <span className="mt-auto text-xs text-slate-600">{km.packages.delivery(translate(pkg.delivery_time))}</span>
    </label>
  );
}
