import kmAdmin from '../locales/kmAdmin';
import { contextRows as alertContextRows } from './alerts';
import { formatCode } from './codes';
import { formatUsd } from './format';
import { getSupplierName } from './suppliers';

export const ISSUE_SEVERITIES = ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW'];
export const ISSUE_STATUSES = ['ACTIVE', 'OPEN', 'ACKNOWLEDGED', 'RESOLVED'];
export const ISSUE_ITEM_TYPES = ['alert', 'order'];

const SEVERITY_VARIANTS = { CRITICAL: 'destructive', HIGH: 'warning', MEDIUM: 'secondary', LOW: 'outline' };
const STATUS_VARIANTS = { OPEN: 'warning', ACKNOWLEDGED: 'secondary', RESOLVED: 'success', SUPPRESSED: 'secondary', ACTIVE: 'warning' };

export const getIssueSeverity = (severity) => ({
  label: kmAdmin.actionCenter.severities[severity] ?? severity,
  variant: SEVERITY_VARIANTS[severity] ?? 'secondary',
});

export const getIssueStatus = (status) => ({
  label: kmAdmin.actionCenter.statuses[status] ?? status,
  variant: STATUS_VARIANTS[status] ?? 'secondary',
});

export const getItemType = (itemType) => kmAdmin.actionCenter.itemTypes[itemType] ?? itemType;

export const getTimelineKind = (kind) => kmAdmin.actionCenter.timelineKinds[kind] ?? kind;

/**
 * An age of minutes in Khmer: minutes under an hour, then whole hours, then whole days.
 */
export const formatAge = (minutes) => {
  const count = Math.max(0, Number(minutes) || 0);

  if (count < 60) {
    return kmAdmin.actionCenter.age.minutes(Math.floor(count));
  }
  if (count < 24 * 60) {
    return kmAdmin.actionCenter.age.hours(Math.floor(count / 60));
  }

  return kmAdmin.actionCenter.age.days(Math.floor(count / (24 * 60)));
};

const EXTRA_LABELS = kmAdmin.actionCenter.context;

const booleanLabel = (value) =>
  value ? kmAdmin.actionCenter.context.booleanYes : kmAdmin.actionCenter.context.booleanNo;

const EXTRA_FORMATTERS = {
  failure_reason: formatCode,
  payment_mismatch_flag: booleanLabel,
  fulfillment_supplier: getSupplierName,
  amount_usd: formatUsd,
};

/**
 * The context of an issue as label and value pairs. Keys of alerts keep their texts; other keys only appear when they
 * have a Khmer label, so no raw key is shown.
 */
export const contextRows = (context) => {
  const entries = Object.entries(context ?? {});
  const extraKeys = Object.keys(EXTRA_LABELS).filter((key) => !['booleanYes', 'booleanNo'].includes(key));
  const forAlerts = Object.fromEntries(entries.filter(([key]) => !extraKeys.includes(key)));
  const extra = entries
    .filter(([key, value]) => extraKeys.includes(key) && value !== null && value !== undefined && value !== '')
    .map(([key, value]) => [EXTRA_LABELS[key], (EXTRA_FORMATTERS[key] ?? String)(value)]);

  return [...alertContextRows(forAlerts), ...extra];
};
