import Button from '../../components/Button';
import Table from '../../components/Table';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { formatPrice, formatUsd } from '../../utils/format';
import { getRobuxRoute } from '../../utils/robux';
import ProfitText from './ProfitText';

const COLUMNS = [
  km.fields.package,
  'SKU',
  kmAdmin.common.cost,
  kmAdmin.packages.price,
  kmAdmin.common.profit,
  kmAdmin.common.status,
  kmAdmin.packages.action,
];

/** While the sale of a route of Robux is paused, customers cannot buy its active packages either. */
const getStatus = (pkg, pausedRoutes) => {
  if (!pkg.is_active) {
    return kmAdmin.packages.inactive;
  }

  return pausedRoutes.includes(getRobuxRoute(pkg.primary_sku)) ? kmAdmin.packages.paused : kmAdmin.packages.active;
};

export default function PackageTable({ packages, pausedRoutes, onEdit }) {
  return (
    <Table label={kmAdmin.nav.packages} columns={COLUMNS}>
      {packages.map((pkg) => (
        <tr key={pkg.id} className={pkg.is_active ? '' : 'bg-slate-50 text-slate-600'}>
          <td className="px-4 py-3">
            <span className="block font-semibold">{pkg.name}</span>
            {pkg.badge_note && <span className="text-slate-600">{pkg.badge_note}</span>}
          </td>
          <td className="px-4 py-3">
            <span className="block whitespace-nowrap">{pkg.primary_sku}</span>
            {pkg.backup_sku && <span className="whitespace-nowrap text-slate-600">Backup: {pkg.backup_sku}</span>}
          </td>
          <td className="px-4 py-3">{formatUsd(pkg.cost_price)}</td>
          <td className="whitespace-nowrap px-4 py-3">{formatPrice(pkg.sell_price_usd, pkg.sell_price_khr)}</td>
          <td className="whitespace-nowrap px-4 py-3">
            <ProfitText price={pkg.sell_price_usd} cost={pkg.cost_price} />
          </td>
          <td className="px-4 py-3">{getStatus(pkg, pausedRoutes)}</td>
          <td className="px-4 py-3">
            <Button size="small" variant="secondary" onClick={() => onEdit(pkg)}>
              {kmAdmin.packages.edit} <span className="sr-only">{pkg.name}</span>
            </Button>
          </td>
        </tr>
      ))}
    </Table>
  );
}
