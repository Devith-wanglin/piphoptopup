import { useState } from 'react';
import Button from '../../components/Button';
import Card from '../../components/Card';
import Field from '../../components/Field';
import { formatStatus } from '../../utils/format';
import { GAMES } from '../../utils/games';

const STATUSES = ['pending_payment', 'paid', 'processing', 'completed', 'manual_review', 'failed'];

const EMPTY = { order_number: '', status: '', game: '', from: '', to: '' };

const readQuery = (query) => {
  const params = new URLSearchParams(query);

  return Object.fromEntries(Object.keys(EMPTY).map((name) => [name, params.get(name) ?? '']));
};

export default function OrderFilters({ query, onApply }) {
  const [values, setValues] = useState(() => readQuery(query));
  const [shownQuery, setShownQuery] = useState(query);

  // The URL also changes through the back button.
  if (query !== shownQuery) {
    setShownQuery(query);
    setValues(readQuery(query));
  }

  const setValue = (name) => (value) => setValues((previous) => ({ ...previous, [name]: value }));

  const handleSubmit = (event) => {
    event.preventDefault();
    const filters = Object.entries(values).map(([name, value]) => [name, value.trim()]);

    onApply(Object.fromEntries(filters.filter(([, value]) => value)));
  };

  const handleReset = () => {
    setValues(EMPTY);
    onApply({});
  };

  return (
    <Card>
      <form onSubmit={handleSubmit} className="grid grid-cols-2 items-end gap-3 lg:grid-cols-6">
        <div className="col-span-2">
          <Field
            id="order-number"
            label="Order number"
            type="search"
            placeholder="TKH-20250101-0001"
            autoComplete="off"
            value={values.order_number}
            onChange={setValue('order_number')}
          />
        </div>
        <Field as="select" id="status" label="Status" value={values.status} onChange={setValue('status')}>
          <option value="">All</option>
          {STATUSES.map((status) => (
            <option key={status} value={status}>
              {formatStatus(status)}
            </option>
          ))}
        </Field>
        <Field as="select" id="game" label="Game" value={values.game} onChange={setValue('game')}>
          <option value="">All</option>
          {GAMES.map(({ slug, name }) => (
            <option key={slug} value={slug}>
              {name}
            </option>
          ))}
        </Field>
        <Field id="from" label="From (KH time)" type="date" value={values.from} onChange={setValue('from')} />
        <Field id="to" label="To (KH time)" type="date" min={values.from} value={values.to} onChange={setValue('to')} />
        <div className="col-span-2 flex gap-3 lg:col-span-6">
          <Button type="submit" size="small">
            Filter
          </Button>
          <Button size="small" variant="secondary" onClick={handleReset}>
            Reset
          </Button>
        </div>
      </form>
    </Card>
  );
}
