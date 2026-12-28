import { Badge } from '@/components/ui/badge';
import Button from '../../components/Button';
import Table from '../../components/Table';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';
import { getGameName } from '../../utils/games';
import { getMappingState } from '../../utils/mappings';

const COLUMNS = [
  km.fields.package,
  kmAdmin.order.supplier,
  kmAdmin.suppliers.product,
  kmAdmin.common.status,
  kmAdmin.packages.action,
];

const SUPPLIERS = { topix: 'Topix', limblox: 'LimbLox' };

export default function MappingTable({ mappings, onOpen }) {
  return (
    <Table label={kmAdmin.suppliers.mappings} columns={COLUMNS}>
      {mappings.map((mapping) => {
        const { label, variant } = getMappingState(mapping.state);

        return (
          <tr key={mapping.id}>
            <td className="px-4 py-3">
              <span className="block font-semibold">{mapping.package.name}</span>
              <span className="block text-muted-foreground">{getGameName(mapping.package.game)}</span>
              {!mapping.package.is_active && <span className="text-muted-foreground">{kmAdmin.packages.inactive}</span>}
            </td>
            <td className="px-4 py-3">{SUPPLIERS[mapping.supplier] ?? mapping.supplier}</td>
            <td className="px-4 py-3">
              <span className="block whitespace-nowrap">{mapping.product_code}</span>
              {mapping.is_shared_pool && (
                <span className="text-muted-foreground">{kmAdmin.suppliers.pool(mapping.pool_units)}</span>
              )}
            </td>
            <td className="px-4 py-3">
              <Badge variant={variant} className="whitespace-nowrap">
                {label}
              </Badge>
              {mapping.has_duplicate && (
                <span className="mt-1 block text-xs font-semibold text-warning">{kmAdmin.suppliers.duplicate}</span>
              )}
              {mapping.verified_at && (
                <span className="mt-1 block text-xs text-muted-foreground">
                  {mapping.verified_by} · {formatKhTime(mapping.verified_at)}
                </span>
              )}
              {mapping.note && <span className="mt-1 block max-w-xs break-words text-xs text-muted-foreground">{mapping.note}</span>}
            </td>
            <td className="px-4 py-3">
              <Button size="small" variant="secondary" onClick={() => onOpen(mapping)}>
                {kmAdmin.suppliers.check}{' '}
                <span className="sr-only">
                  {mapping.package.name} {SUPPLIERS[mapping.supplier] ?? mapping.supplier}
                </span>
              </Button>
            </td>
          </tr>
        );
      })}
    </Table>
  );
}
