import { useState } from 'react';
import kmAdmin from '../locales/kmAdmin';
import Button from './Button';
import Field from './Field';

/**
 * Filters of a list that live in the URL. A choice counts at once, a search after Enter. Both start at the first page again.
 * `filters` are { name, label, options } for a list of [value, text], or { name, label, type: 'date' }.
 */
export default function UrlFilters({ id, filters, searchLabel, query, onApply }) {
  const params = new URLSearchParams(query);
  const savedText = params.get('q') ?? '';
  const [text, setText] = useState(savedText);
  const [shownText, setShownText] = useState(savedText);

  // The URL also changes through the back button.
  if (savedText !== shownText) {
    setShownText(savedText);
    setText(savedText);
  }

  const apply = (changes) => {
    const names = [...(searchLabel ? ['q'] : []), ...filters.map(({ name }) => name)];
    const next = names.map((name) => [name, changes[name] ?? params.get(name) ?? '']);
    onApply(Object.fromEntries(next.filter(([, value]) => value)));
  };

  const handleSubmit = (event) => {
    event.preventDefault();
    apply({ q: text.trim() });
  };

  return (
    <div className="grid grid-cols-2 items-end gap-3 lg:grid-cols-4">
      {searchLabel && (
        <form role="search" onSubmit={handleSubmit} className="col-span-2 flex items-end gap-3 lg:col-span-4">
          <div className="min-w-0 max-w-md flex-1">
            <Field id={`${id}-q`} label={searchLabel} type="search" autoComplete="off" maxLength={100} value={text} onChange={setText} />
          </div>
          <div className="pb-1">
            <Button type="submit" size="small">
              {kmAdmin.orders.filter}
            </Button>
          </div>
        </form>
      )}
      {filters.map(({ name, label, options, type }) =>
        options ? (
          <Field key={name} as="select" id={`${id}-${name}`} label={label} value={params.get(name) ?? ''} onChange={(value) => apply({ [name]: value })}>
            <option value="">{kmAdmin.common.all}</option>
            {options.map(([value, option]) => (
              <option key={value} value={value}>
                {option}
              </option>
            ))}
          </Field>
        ) : (
          <Field key={name} type={type} id={`${id}-${name}`} label={label} value={params.get(name) ?? ''} onChange={(value) => apply({ [name]: value })} />
        ),
      )}
    </div>
  );
}
