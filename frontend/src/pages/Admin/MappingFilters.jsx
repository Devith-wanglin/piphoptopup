import Field from '../../components/Field';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { GAMES } from '../../utils/games';
import { getMappingState, MAPPING_STATES } from '../../utils/mappings';

const FILTERS = [
  {
    name: 'supplier',
    label: kmAdmin.order.supplier,
    options: [
      ['topix', 'Topix'],
      ['limblox', 'LimbLox'],
    ],
  },
  { name: 'state', label: kmAdmin.common.status, options: MAPPING_STATES.map((state) => [state, getMappingState(state).label]) },
  { name: 'game', label: km.fields.game, options: GAMES.map(({ slug, name }) => [slug, name]) },
];

/**
 * Every choice counts at once and starts at the first page again.
 */
export default function MappingFilters({ query, onApply }) {
  const params = new URLSearchParams(query);

  const handleChange = (name, value) => {
    const next = FILTERS.map((filter) => [filter.name, filter.name === name ? value : params.get(filter.name)]);
    onApply(Object.fromEntries(next.filter(([, chosen]) => chosen)));
  };

  return (
    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
      {FILTERS.map(({ name, label, options }) => (
        <Field
          key={name}
          as="select"
          id={`mapping-${name}`}
          label={label}
          value={params.get(name) ?? ''}
          onChange={(value) => handleChange(name, value)}
        >
          <option value="">{kmAdmin.common.all}</option>
          {options.map(([value, text]) => (
            <option key={value} value={value}>
              {text}
            </option>
          ))}
        </Field>
      ))}
    </div>
  );
}
