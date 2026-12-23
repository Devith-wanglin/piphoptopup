import { useCallback, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { listPins } from '../../api/admin/pins';
import Alert from '../../components/Alert';
import FetchStatus from '../../components/FetchStatus';
import Field from '../../components/Field';
import Pagination from '../../components/Pagination';
import useFetch from '../../hooks/useFetch';
import { formatStatus } from '../../utils/format';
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
    setMessage(
      `Added ${added} ${added === 1 ? 'code' : 'codes'} for $${value}.${skipped > 0 ? ` Skipped ${skipped} that we already had.` : ''}`,
    );
    reload();
  };

  return (
    <>
      <h1 className="text-2xl font-bold">Roblox PINs</h1>
      {message && <Alert tone="success">{message}</Alert>}
      {!data && <FetchStatus isLoading={isLoading} error={error} onRetry={reload} />}
      {data && (
        <>
          {data.stock.length === 0 && (
            <p className="text-slate-600">
              There is no active Roblox package. Create one with an SKU such as RBX-PIN-10 first.
            </p>
          )}
          {lowStock.length > 0 && (
            <Alert tone="warning">
              <p className="font-semibold">
                Low stock: {lowStock.map((count) => `$${count.value_usd} (${count.available} left)`).join(', ')}
              </p>
              <p>Customers cannot order a value without available codes.</p>
            </Alert>
          )}
          {data.stock.length > 0 && (
            <>
              <dl className="grid grid-cols-3 gap-3">
                {data.stock.map((count) => (
                  <StatTile key={count.value_usd} label={`$${count.value_usd} available`} value={count.available} />
                ))}
              </dl>
              <AddPinsForm values={data.stock.map((count) => count.value_usd)} onAdded={handleAdded} />
            </>
          )}
          <div className="flex flex-wrap items-end justify-between gap-3">
            <h2 className="font-bold">{data.meta.total === 1 ? '1 code' : `${data.meta.total} codes`}</h2>
            <div className="w-40">
              <Field
                as="select"
                id="pin-status"
                label="Status"
                value={status}
                onChange={(next) => setSearchParams(next ? { status: next } : {})}
              >
                <option value="">All</option>
                {STATUSES.map((name) => (
                  <option key={name} value={name}>
                    {formatStatus(name)}
                  </option>
                ))}
              </Field>
            </div>
          </div>
          {data.data.length === 0 ? (
            <p className="py-6 text-center text-slate-600">There are no codes here.</p>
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
