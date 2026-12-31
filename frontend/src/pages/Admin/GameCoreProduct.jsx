import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { linkGameCoreProduct, pauseGameCoreProduct } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatUsd } from '../../utils/format';
import FreshnessLabel from './FreshnessLabel';
import ProfitText from './ProfitText';
import StockBadge from './StockBadge';

const TEXTS = kmAdmin.gameCore;

/**
 * One product of GameCore: link it to the package of the same amount, then start and stop its sale. `onChanged` receives the new list
 * and a text.
 */
export default function GameCoreProduct({ product, onChanged }) {
  const [error, setError] = useState(null);
  const [isSaving, setIsSaving] = useState(false);
  const { id, name, kind, regions, cost_usd: cost, packages, is_started: isStarted } = product;
  const isLinked = packages.length > 0;
  const canLink = kind === 'card' || product.has_package;
  // Two products can have the same name, one as a card and one for a username.
  const label = `${name} (${TEXTS.kinds[kind]}, ${product.product_id})`;

  const save = async (request, text) => {
    setIsSaving(true);
    setError(null);
    try {
      onChanged(await request(), text);
    } catch (saveError) {
      setError(saveError);
    } finally {
      setIsSaving(false);
    }
  };

  return (
    <li aria-label={label} className="space-y-2 py-3 text-sm first:pt-0 last:pb-0">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-64 space-y-1">
          <h4 className="flex flex-wrap items-center gap-2 text-base font-semibold">
            {name}
            <Badge variant="secondary">{TEXTS.kinds[kind]}</Badge>
            {isLinked && <Badge variant={isStarted ? 'success' : 'outline'}>{isStarted ? kmAdmin.robux.onSale : kmAdmin.robux.paused}</Badge>}
          </h4>
          <p className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <StockBadge status={product.status} />
            {cost !== null && (
              <span>
                {kmAdmin.common.cost} <span className="font-semibold tabular-nums">{formatUsd(cost)}</span>
              </span>
            )}
            <span className="text-muted-foreground">{regions.join(', ')}</span>
          </p>
          {packages.map((pkg) => (
            <p key={pkg.id}>
              {TEXTS.package} {pkg.primary_sku}
              {!pkg.is_active && ` (${kmAdmin.packages.inactive})`}: {formatUsd(pkg.sell_price_usd)} · {kmAdmin.common.profit}{' '}
              <ProfitText price={pkg.sell_price_usd} cost={cost ?? ''} />
            </p>
          ))}
          {isLinked && (
            <p>
              <FreshnessLabel observedAt={product.observed_at} isStale={product.is_stale} />
            </p>
          )}
        </div>
        {isLinked ? (
          <Button
            size="small"
            variant={isStarted ? 'secondary' : 'primary'}
            isLoading={isSaving}
            onClick={() => save(() => pauseGameCoreProduct(id, isStarted), (isStarted ? kmAdmin.robux.stopped : kmAdmin.robux.started)(name))}
          >
            {isStarted ? kmAdmin.robux.stop : kmAdmin.robux.start} <span className="sr-only">{label}</span>
          </Button>
        ) : (
          canLink && (
            <Button size="small" variant="secondary" isLoading={isSaving} onClick={() => save(() => linkGameCoreProduct(id), TEXTS.linked(name))}>
              {TEXTS.link} <span className="sr-only">{label}</span>
            </Button>
          )
        )}
      </div>
      {!isLinked && !canLink && <p className="text-muted-foreground">{TEXTS.noInstant}</p>}
      {cost !== null && packages.some((pkg) => Number(pkg.sell_price_usd) < Number(cost)) && (
        <p className="font-medium text-warning">{TEXTS.loss}</p>
      )}
      {isStarted && product.is_stale && <p className="font-medium text-warning">{TEXTS.stale}</p>}
      {error && <Alert>{getErrorMessage(error)}</Alert>}
    </li>
  );
}
