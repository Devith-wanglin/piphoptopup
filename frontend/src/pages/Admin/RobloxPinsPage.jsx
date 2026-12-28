import { useCallback, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { listPins } from '../../api/admin/pins';
import Alert from '../../components/Alert';
import EmptyState from '../../components/EmptyState';
import FetchStatus from '../../components/FetchStatus';
import Field from '../../components/Field';
import Pagination from '../../components/Pagination';
import useFetch from '../../hooks/useFetch';
import kmAdmin from '../../locales/kmAdmin';
import { formatCode } from '../../utils/codes';
import AddPinsForm from './AddPinsForm';
import PinTable from './PinTable';
import StatTile from './StatTile';

const STATUSES = ['available', 'reserved', 'used', 'void'];

/**
 * The stock of Roblox gift card codes. The filter and the page live in the URL, like those of the orders.
 */
export default function RobloxPinsPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const status = searchParams.get('status') ?? '';
  const page = Number(searchParams.get('page')) || 1;
  const load = useCallback(() => listPins({ page, ...(status && { status }) }), [page, status]);
  const { data, error, isLoading, reload } = useFetch(load);
  const [message, setMessage] = useState(null);

  const lowStock = data?.stock.filter((count) => count.is_low) ?? [];

  const handleAdded = ({ added, skipped, value }) => {
    setMessage(`${kmAdmin.pins.added(added, value)}${skipped > 0 ? ` ${kmAdmin.pins.skipped(skipped)}` : ''}`);
    reload();
  };

  return (
    <>
      <h1 className="text-2xl font-bold">Roblox PIN</h1>
      {message && <Alert tone="success">{message}</Alert>}
      {!data && <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />}
      {data && (
        <>
          {data.stock.length === 0 && <p className="text-slate-600">{kmAdmin.pins.noPackage}</p>}
          {lowStock.length > 0 && (
            <Alert tone="warning">
              <p className="font-semibold">
                {kmAdmin.pins.lowStock(
                  lowStock.map((count) => kmAdmin.pins.left(count.value_usd, count.available)).join(', '),
                )}
              </p>
              <p>{kmAdmin.pins.lowStockHint}</p>
            </Alert>
          )}
          {data.stock.length > 0 && (
            <>
              <dl className="grid grid-cols-3 gap-3">
                {data.stock.map((count) => (
                  <StatTile key={count.value_usd} label={kmAdmin.pins.available(count.value_usd)} value={count.available} />
                ))}
              </dl>
              <AddPinsForm values={data.stock.map((count) => count.value_usd)} onAdded={handleAdded} />
            </>
          )}
          <div className="flex flex-wrap items-end justify-between gap-3">
            <h2 className="font-bold">{kmAdmin.pins.count(data.meta.total)}</h2>
            <div className="w-40">
              <Field
                as="select"
                id="pin-status"
                label={kmAdmin.common.status}
                value={status}
                onChange={(next) => setSearchParams(next ? { status: next } : {})}
              >
                <option value="">{kmAdmin.common.all}</option>
                {STATUSES.map((name) => (
                  <option key={name} value={name}>
                    {formatCode(name)}
                  </option>
                ))}
              </Field>
            </div>
          </div>
          {data.data.length === 0 ? (
            <EmptyState>{kmAdmin.pins.none}</EmptyState>
          ) : (
            <PinTable pins={data.data} />
          )}
          <Pagination
            page={data.meta.current_page}
            lastPage={data.meta.last_page}
            onPageChange={(next) => setSearchParams({ ...(status && { status }), page: next })}
          />
        </>
      )}
    </>
  );
}
