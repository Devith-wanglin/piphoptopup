import { useState } from 'react';
import { listGameCore, setGameCorePrices, syncGameCore } from '../../api/admin/packages';
import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import FetchStatus from '../../components/FetchStatus';
import Field from '../../components/Field';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import GameCoreProduct from './GameCoreProduct';

const TEXTS = kmAdmin.gameCore;

/**
 * The Roblox products of GameCore: load them, link them to our packages, set the prices of all linked packages, and start the sale.
 * `onChanged` is called when the packages may have changed too.
 */
export default function GameCoreProducts({ onChanged }) {
  const { data: loaded, error: listError, isLoading, reload } = useFetch(listGameCore);
  // Every action answers with the new list.
  const [changed, setChanged] = useState(null);
  const [message, setMessage] = useState(null);
  const [error, setError] = useState(null);
  const [savingAction, setSavingAction] = useState(null);
  const [kind, setKind] = useState('card');
  const [markup, setMarkup] = useState('10');

  const data = changed ?? loaded;
  const linked = data?.products.filter(({ packages }) => packages.length > 0) ?? [];
  const others = data?.products.filter((product) => product.kind && product.packages.length === 0) ?? [];
  const unusable = data?.products.filter((product) => !product.kind && product.packages.length === 0) ?? [];

  const handleChanged = (list, text) => {
    setChanged(list);
    setMessage(text);
    onChanged();
  };

  const save = async (action, request, getText) => {
    setSavingAction(action);
    setError(null);
    setMessage(null);
    try {
      const list = await request();
      handleChanged(list, getText(list));
    } catch (saveError) {
      setError(saveError);
    } finally {
      setSavingAction(null);
    }
  };

  const handlePrices = (event) => {
    event.preventDefault();
    save('prices', () => setGameCorePrices(kind, markup), ({ updated }) => TEXTS.priced(updated));
  };

  return (
    <Card>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 className="font-bold">{TEXTS.title}</h3>
        {data?.is_enabled && (
          <Button
            size="small"
            variant="secondary"
            isLoading={savingAction === 'load'}
            onClick={() => save('load', syncGameCore, ({ products }) => TEXTS.loaded(products.length))}
          >
            {savingAction === 'load' ? TEXTS.loading : TEXTS.load}
          </Button>
        )}
      </div>
      <p className="text-sm text-muted-foreground">
        {TEXTS.hint} {TEXTS.fee}
      </p>
      {!data && <FetchStatus isLoading={isLoading} error={listError} onRetry={reload} />}
      {data && !data.is_enabled && <Alert tone="warning">{TEXTS.disabled}</Alert>}
      {data?.is_enabled && data.products.length === 0 && <p className="text-sm">{TEXTS.empty}</p>}
      {message && <Alert tone="success">{message}</Alert>}
      {error && !error.details?.markup_percent && <Alert>{getErrorMessage(error)}</Alert>}
      {linked.length > 0 && (
        <>
          <form noValidate onSubmit={handlePrices} className="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm">
            <div className="flex flex-wrap items-end gap-3">
              <Field as="select" id="gamecore-kind" label={TEXTS.pricesFor} value={kind} disabled={savingAction !== null} onChange={setKind}>
                {Object.entries(TEXTS.kinds).map(([value, text]) => (
                  <option key={value} value={value}>
                    {text}
                  </option>
                ))}
              </Field>
              <Field
                id="gamecore-markup"
                label={kmAdmin.robux.markup}
                inputMode="decimal"
                autoComplete="off"
                value={markup}
                disabled={savingAction !== null}
                error={error?.details?.markup_percent && kmAdmin.robux.markupRule}
                onChange={setMarkup}
              />
              <Button type="submit" size="small" isLoading={savingAction === 'prices'}>
                {TEXTS.prices}
              </Button>
            </div>
            <p className="text-slate-600">{TEXTS.pricesHint}</p>
          </form>
          <ul className="divide-y divide-border">
            {linked.map((product) => (
              <GameCoreProduct key={product.id} product={product} onChanged={handleChanged} />
            ))}
          </ul>
        </>
      )}
      {others.length > 0 && (
        <details open={linked.length === 0}>
          <summary className="cursor-pointer py-2 text-sm font-semibold">{TEXTS.others(others.length)}</summary>
          <ul className="divide-y divide-border pt-2">
            {others.map((product) => (
              <GameCoreProduct key={product.id} product={product} onChanged={handleChanged} />
            ))}
          </ul>
        </details>
      )}
      {unusable.length > 0 && (
        <details>
          <summary className="cursor-pointer py-2 text-sm font-semibold">{TEXTS.unusable(unusable.length)}</summary>
          <ul className="space-y-1 pt-2 text-sm text-muted-foreground">
            {unusable.map(({ id, name, problem }) => (
              <li key={id}>
                {name}: {TEXTS.problems[problem] ?? problem}
              </li>
            ))}
          </ul>
        </details>
      )}
    </Card>
  );
}
