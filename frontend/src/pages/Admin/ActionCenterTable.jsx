import { Badge } from '@/components/ui/badge';
import Button from '../../components/Button';
import Table from '../../components/Table';
import kmAdmin from '../../locales/kmAdmin';
import { formatAge, getItemType } from '../../utils/actionCenter';
import { getSupplierName } from '../../utils/suppliers';
import { IssueSeverityBadge, IssueStatusBadge } from './ActionCenterBadges';

const COLUMNS = [
  kmAdmin.actionCenter.severity,
  kmAdmin.actionCenter.columns.issue,
  kmAdmin.actionCenter.columns.related,
  kmAdmin.actionCenter.columns.age,
  kmAdmin.common.status,
  kmAdmin.packages.action,
];

export default function ActionCenterTable({ issues, onOpen }) {
  return (
    <Table label={kmAdmin.nav.actionCenter} columns={COLUMNS}>
      {issues.map((issue) => (
        <tr key={issue.id}>
          <td className="px-4 py-3">
            <IssueSeverityBadge severity={issue.severity} />
          </td>
          <td className="px-4 py-3">
            <Badge variant="outline" className="mb-1 whitespace-nowrap">
              {getItemType(issue.item_type)}
            </Badge>
            <span className="block font-semibold">{issue.title}</span>
            {issue.description && <span className="block max-w-md text-muted-foreground">{issue.description}</span>}
          </td>
          <td className="px-4 py-3">
            {issue.supplier && <span className="block font-medium">{getSupplierName(issue.supplier)}</span>}
            {issue.package && <span className="block text-muted-foreground">{issue.package.name}</span>}
            {issue.order && <span className="block whitespace-nowrap text-muted-foreground">{issue.order.order_number}</span>}
          </td>
          <td className="whitespace-nowrap px-4 py-3">{formatAge(issue.age_minutes)}</td>
          <td className="px-4 py-3">
            <IssueStatusBadge status={issue.status} />
          </td>
          <td className="px-4 py-3">
            <Button size="small" variant="secondary" onClick={() => onOpen(issue.id)}>
              {kmAdmin.actionCenter.view} <span className="sr-only">{issue.title}</span>
            </Button>
          </td>
        </tr>
      ))}
    </Table>
  );
}
