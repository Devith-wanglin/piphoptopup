import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { pauseRobuxRoute, setRoutePrices } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Field from '../../components/Field';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatCost, formatRobux } from '../../utils/stock';
import FreshnessLabel from './FreshnessLabel';
import StockBadge from './StockBadge';

/** What the owner has to know about the packages of a route. Null when everything is in order. */
const getProblem = ({ packages }) => {
  if (packages.total === 0) {
    return kmAdmin.robux.noPackage;
  }

  return packages.active === 0 ? kmAdmin.robux.allInactive : null;
};

/**
 * One route of Robux: its stock, the switch of its sale, and the prices of all of its packages. When all packages are
 * inactive, the server switches them on with the start.
 */
export default function RobuxSale({ route, onSaved }) {
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);
  const [isPricing, setIsPricing] = useState(false);
  const [markup, setMarkup] = useState('10');

  const { name, packages } = route;
  const isOnSale = !route.is_paused && packages.active > 0;
  const markupId = `markup-${route.route}`;

  const save = async (request, getText) => {
    setIsSaving(true);
    setError(null);
    try {
      onSaved(getText(await request()));
      setIsPricing(false);
    } catch (saveError) {
      setError(saveError);
    } finally {
      setIsSaving(false);
    }
  };

  const handleSwitch = () =>
    save(
      () => pauseRobuxRoute(route.route, isOnSale),
      () => (isOnSale ? kmAdmin.robux.stopped : kmAdmin.robux.started)(name),
    );

  const handlePrices = (event) => {
    event.preventDefault();
    save(
      () => setRoutePrices(route.route, markup),
      ({ created, updated, without_price: withoutPrice }) =>
        [
          `${name}: ${kmAdmin.robux.priced(created, updated)}`,
          withoutPrice.length > 0 && kmAdmin.robux.withoutPrice(withoutPrice.map((robux) => robux.toLocaleString('en-US')).join(', ')),
        ]
          .filter(Boolean)
          .join(' '),
    );
  };

  return (
    <li className="space-y-3 py-4 text-sm first:pt-0 last:pb-0">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-64 space-y-1">
          <h4 className="flex flex-wrap items-center gap-2 text-base font-semibold">
            {name}
            <Badge variant={isOnSale ? 'success' : 'outline'}>{isOnSale ? kmAdmin.robux.onSale : kmAdmin.robux.paused}</Badge>
          </h4>
          <p className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <StockBadge status={route.status} />
            {route.quantity !== null && <span className="font-semibold tabular-nums">{formatRobux(route.quantity)}</span>}
            {route.max_per_order !== null && <span>{kmAdmin.stock.maxPerOrder(formatRobux(route.max_per_order))}</span>}
          </p>
          <p className="text-muted-foreground">
            {[
              route.cost_usd !== null && formatCost(route.cost_usd, true),
              kmAdmin.robux.minimum(formatRobux(route.min_robux)),
              packages.total > 0 && kmAdmin.robux.packages(packages.active, packages.total),
            ]
              .filter(Boolean)
              .join(' · ')}
          </p>
          <p>
            <FreshnessLabel observedAt={route.observed_at} isStale={route.is_stale} />
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button size="small" variant="secondary" disabled={isSaving} onClick={() => setIsPricing((previous) => !previous)}>
            {kmAdmin.robux.setPrices} <span className="sr-only">{name}</span>
          </Button>
          {packages.total > 0 && (
            <Button size="small" variant={isOnSale ? 'secondary' : 'primary'} isLoading={isSaving} onClick={handleSwitch}>
              {isOnSale ? kmAdmin.robux.stop : kmAdmin.robux.start} <span className="sr-only">{name}</span>
            </Button>
          )}
        </div>
      </div>
      {getProblem(route) && <p className="font-medium text-warning">{getProblem(route)}</p>}
      {isPricing && (
        <form noValidate onSubmit={handlePrices} className="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
          <p className="text-slate-600">{kmAdmin.robux.pricesHint(name)}</p>
          <div className="flex flex-wrap items-end gap-3">
            <Field
              id={markupId}
              label={kmAdmin.robux.markup}
              inputMode="decimal"
              autoComplete="off"
              value={markup}
              disabled={isSaving}
              error={error?.details?.markup_percent && kmAdmin.robux.markupRule}
              onChange={setMarkup}
            />
            <Button type="submit" size="small" isLoading={isSaving}>
              {kmAdmin.robux.apply}
            </Button>
          </div>
        </form>
      )}
      {error && !error.details?.markup_percent && <Alert>{getErrorMessage(error)}</Alert>}
    </li>
  );
}
