import { Badge } from '@/components/ui/badge';
import { getIssueSeverity, getIssueStatus } from '../../utils/actionCenter';

export function IssueSeverityBadge({ severity }) {
  const { label, variant } = getIssueSeverity(severity);

  return (
    <Badge variant={variant} className="whitespace-nowrap">
      {label}
    </Badge>
  );
}

export function IssueStatusBadge({ status }) {
  const { label, variant } = getIssueStatus(status);

  return (
    <Badge variant={variant} className="whitespace-nowrap">
      {label}
    </Badge>
  );
}
