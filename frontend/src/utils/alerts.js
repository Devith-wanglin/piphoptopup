import km from '../locales/km';
import kmAdmin from '../locales/kmAdmin';
import { formatCode } from './codes';
import { formatKhTime } from './format';
import { formatRobux, getStockReason, getStockStatus } from './stock';
import { getSupplierName } from './suppliers';

export const ALERT_STATUSES = ['OPEN', 'ACKNOWLEDGED', 'RESOLVED', 'SUPPRESSED'];
export const ALERT_SEVERITIES = ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW'];

const SEVERITY_VARIANTS = { CRITICAL: 'destructive', HIGH: 'warning', MEDIUM: 'secondary', LOW: 'outline' };
const STATUS_VARIANTS = { OPEN: 'warning', ACKNOWLEDGED: 'secondary', RESOLVED: 'success', SUPPRESSED: 'secondary' };
const DELIVERY_VARIANTS = { PENDING: 'secondary', DELIVERED: 'success', FAILED: 'destructive' };

export { getSupplierName };

export const getAlertType = (type) => kmAdmin.alerts.types[type] ?? type;

export const getSeverity = (severity) => ({
  label: kmAdmin.alerts.severities[severity] ?? severity,
  variant: SEVERITY_VARIANTS[severity] ?? 'secondary',
});

export const getAlertStatus = (status) => ({
  label: kmAdmin.alerts.statuses[status] ?? status,
  variant: STATUS_VARIANTS[status] ?? 'secondary',
});

export const getDeliveryStatus = (status) => ({
  label: kmAdmin.alerts.delivery[status] ?? status,
  variant: DELIVERY_VARIANTS[status] ?? 'secondary',
});

const stockStatus = (value) => getStockStatus(value);
const healthLabel = (value) => kmAdmin.stock.healths[value] ?? value;
const reasonLabel = (value) => (value === 'shared_pool' ? kmAdmin.alerts.context.poolReason : (getStockReason(value) ?? value));

const FORMATTERS = {
  supplier: (value) => getSupplierName(value),
  status: stockStatus,
  previous_status: stockStatus,
  order_status: formatCode,
  health: healthLabel,
  previous_health: healthLabel,
  reason: reasonLabel,
  error_category: reasonLabel,
  last_error: reasonLabel,
  quantity: formatRobux,
  age_minutes: kmAdmin.stock.minutes,
  paid_at: formatKhTime,
  is_shared_pool: (value) => (value ? kmAdmin.alerts.context.sharedPool : kmAdmin.alerts.context.ownStock),
};

/**
 * The context of an alert as label and value pairs. A key with no Khmer label is left out, so no raw key is shown.
 *
 * @return list<Array{string, string|number}>
 */
export const contextRows = (context) =>
  Object.entries(context ?? {})
    .filter(([key]) => key in kmAdmin.alerts.context)
    .map(([key, value]) => [
      kmAdmin.alerts.context[key],
      value === null || value === undefined || value === '' ? '-' : (FORMATTERS[key] ?? String)(value),
    ]);

export const linksOf = (alert) => {
  const links = [];
  if (alert.supplier) {
    links.push([kmAdmin.order.supplier, getSupplierName(alert.supplier), '/admin/suppliers']);
  }
  if (alert.package) {
    links.push([km.fields.package, alert.package.name, `/admin/packages?game=${alert.package.game}`]);
    links.push([kmAdmin.alerts.sku, alert.package.primary_sku, `/admin/inventory?q=${encodeURIComponent(alert.package.primary_sku)}`]);
  }
  if (alert.supplier_product) {
    links.push([kmAdmin.suppliers.product, alert.supplier_product.product_code, `/admin/inventory?q=${encodeURIComponent(alert.supplier_product.product_code)}`]);
  }
  if (alert.order) {
    links.push([km.fields.orderNumber, alert.order.order_number, `/admin/orders/${alert.order.id}`]);
  }
  return links;
};
