import UrlFilters from '../../components/UrlFilters';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { GAMES } from '../../utils/games';
import { getMappingState, MAPPING_STATES } from '../../utils/mappings';
import { SUPPLIER_OPTIONS } from '../../utils/suppliers';

const FILTERS = [
  { name: 'supplier', label: kmAdmin.order.supplier, options: SUPPLIER_OPTIONS },
  { name: 'state', label: kmAdmin.common.status, options: MAPPING_STATES.map((state) => [state, getMappingState(state).label]) },
  { name: 'game', label: km.fields.game, options: GAMES.map(({ slug, name }) => [slug, name]) },
];

export default function MappingFilters({ query, onApply }) {
  return <UrlFilters id="mapping" filters={FILTERS} query={query} onApply={onApply} />;
}
