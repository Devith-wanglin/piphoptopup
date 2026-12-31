import { Badge } from '@/components/ui/badge';
import Card from '../../components/Card';
import kmAdmin from '../../locales/kmAdmin';
import { getMappingState } from '../../utils/mappings';
import SupplierBalance from './SupplierBalance';

const VARIANTS = { verified: 'success', not_supported: 'secondary', unknown: 'warning', not_tested: 'warning' };

export default function SupplierCard({ supplier, onSaved }) {
  return (
    <Card>
      <h2 className="text-lg font-bold">{supplier.name}</h2>
      {/* A server from before the balances were watched has none. */}
      {supplier.balance && <SupplierBalance supplier={supplier} onSaved={onSaved} />}
      <dl className="grid grid-cols-3 gap-3">
        {supplier.mappings.map(({ state, total }) => (
          <div key={state}>
            <dt className="text-sm text-muted-foreground">{getMappingState(state).label}</dt>
            <dd className="text-2xl font-semibold">{total}</dd>
          </div>
        ))}
      </dl>
      <details className="text-sm">
        <summary className="cursor-pointer rounded py-2 font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
          {kmAdmin.suppliers.capabilities}
        </summary>
        <ul className="divide-y divide-border">
          {supplier.capabilities.map(({ name, status, evidence }) => (
            <li key={name} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 py-2">
              <span className="font-medium">{kmAdmin.suppliers.capability[name] ?? name}</span>
              <Badge variant={VARIANTS[status] ?? 'secondary'}>{kmAdmin.suppliers.evidence[status] ?? status}</Badge>
              <span lang="en" className="w-full text-muted-foreground">
                {evidence}
              </span>
            </li>
          ))}
        </ul>
      </details>
    </Card>
  );
}
