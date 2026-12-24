import { useState } from 'react';
import Button from '../../components/Button';
import Card from '../../components/Card';
import Field from '../../components/Field';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatCode } from '../../utils/codes';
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
            label={km.fields.orderNumber}
            type="search"
            placeholder="TKH-20250101-0001"
            autoComplete="off"
            value={values.order_number}
            onChange={setValue('order_number')}
          />
        </div>
        <Field
          as="select"
          id="status"
          label={kmAdmin.common.status}
          value={values.status}
          onChange={setValue('status')}
        >
          <option value="">{kmAdmin.common.all}</option>
          {STATUSES.map((status) => (
            <option key={status} value={status}>
              {formatCode(status)}
            </option>
          ))}
        </Field>
        <Field as="select" id="game" label={km.fields.game} value={values.game} onChange={setValue('game')}>
          <option value="">{kmAdmin.common.all}</option>
          {GAMES.map(({ slug, name }) => (
            <option key={slug} value={slug}>
              {name}
            </option>
          ))}
        </Field>
        <Field id="from" label={kmAdmin.orders.from} type="date" value={values.from} onChange={setValue('from')} />
        <Field
          id="to"
          label={kmAdmin.orders.to}
          type="date"
          min={values.from}
          value={values.to}
          onChange={setValue('to')}
        />
        <div className="col-span-2 flex gap-3 lg:col-span-6">
          <Button type="submit" size="small">
            {kmAdmin.orders.filter}
          </Button>
          <Button size="small" variant="secondary" onClick={handleReset}>
            {kmAdmin.orders.reset}
          </Button>
        </div>
      </form>
    </Card>
  );
}
