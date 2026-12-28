import Button from '../../components/Button';
import Table from '../../components/Table';
import kmAdmin from '../../locales/kmAdmin';
import { formatKhTime } from '../../utils/format';
import { getAlertType, getSupplierName } from '../../utils/alerts';
import { AlertStatusBadge, DeliveryBadge, SeverityBadge } from './AlertBadges';

const COLUMNS = [
  kmAdmin.alerts.severity,
  kmAdmin.alerts.columns.alert,
  kmAdmin.order.supplier,
  kmAdmin.alerts.columns.detectedAt,
  kmAdmin.common.status,
  kmAdmin.packages.action,
];

export default function AlertTable({ alerts, onOpen }) {
  return (
    <Table label={kmAdmin.nav.alerts} columns={COLUMNS}>
      {alerts.map((alert) => (
        <tr key={alert.id}>
          <td className="px-4 py-3">
            <SeverityBadge severity={alert.severity} />
          </td>
          <td className="px-4 py-3">
            <span className="block font-semibold">{getAlertType(alert.type)}</span>
            {alert.package && <span className="block text-muted-foreground">{alert.package.name}</span>}
            {alert.order && <span className="block text-muted-foreground">{alert.order.order_number}</span>}
          </td>
          <td className="px-4 py-3">{alert.supplier ? getSupplierName(alert.supplier) : '-'}</td>
          <td className="whitespace-nowrap px-4 py-3 text-muted-foreground">{formatKhTime(alert.detected_at)}</td>
          <td className="px-4 py-3">
            <AlertStatusBadge status={alert.status} />
            {alert.delivery && (
              <span className="mt-1 block">
                <DeliveryBadge status={alert.delivery.status} />
              </span>
            )}
          </td>
          <td className="px-4 py-3">
            <Button size="small" variant="secondary" onClick={() => onOpen(alert.id)}>
              {kmAdmin.alerts.view} <span className="sr-only">{getAlertType(alert.type)}</span>
            </Button>
          </td>
        </tr>
      ))}
    </Table>
  );
}
