import { Badge } from '@/components/ui/badge';
import { getAlertStatus, getDeliveryStatus, getSeverity } from '../../utils/alerts';

export function SeverityBadge({ severity }) {
  const { label, variant } = getSeverity(severity);

  return (
    <Badge variant={variant} className="whitespace-nowrap">
      {label}
    </Badge>
  );
}

export function AlertStatusBadge({ status }) {
  const { label, variant } = getAlertStatus(status);

  return (
    <Badge variant={variant} className="whitespace-nowrap">
      {label}
    </Badge>
  );
}

export function DeliveryBadge({ status }) {
  const { label, variant } = getDeliveryStatus(status);

  return (
    <Badge variant={variant} className="whitespace-nowrap">
      {label}
    </Badge>
  );
}
