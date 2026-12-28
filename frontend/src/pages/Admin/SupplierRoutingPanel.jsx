import { useCallback, useState } from 'react';
import { getRoutingCandidates } from '../../api/admin/routing';
import Alert from '../../components/Alert';
import { Badge } from '@/components/ui/badge';
import Button from '../../components/Button';
import DetailList from '../../components/DetailList';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import kmAdmin from '../../locales/kmAdmin';
import { getErrorMessage } from '../../utils/errorMessages';
import { formatKhTime, formatUsd } from '../../utils/format';
import RoutingConfirmModal from './RoutingConfirmModal';

const LOCKED_CODES = ['ROUTING_OWNER_ONLY', 'ROUTING_2FA_REQUIRED', 'ROUTING_DISABLED'];

const HEALTH_VARIANTS = {
  HEALTHY: 'success',
  DEGRADED: 'warning',
  UNAVAILABLE: 'destructive',
  UNKNOWN: 'outline',
};

const OUTCOME_TONES = {
  accepted: 'success',
  pending: 'success',
  reconciliation_required: 'warning',
  refused: 'error',
  failed: 'error',
};

const supplierNameOf = (data, code) =>
  data.candidates.find((candidate) => candidate.supplier.code === code)?.supplier.name ?? code;

export default function SupplierRoutingPanel({ orderId, onChanged }) {
  const load = useCallback(() => getRoutingCandidates(orderId), [orderId]);
  const { data, error, isLoading, reload, refresh } = useFetch(load);
  const [selected, setSelected] = useState(null);
  const [submitted, setSubmitted] = useState(null);
  const { routing } = kmAdmin;

  const handleSubmitted = (decision, candidate) => {
    setSelected(null);
    setSubmitted({ decision, message: routing.success(candidate.supplier.name) });
    onChanged?.(routing.success(candidate.supplier.name));
  };

  const decision = submitted?.decision ?? data?.active_decision ?? null;
  const candidates = data?.candidates ?? [];
  const hasStale = candidates.some(
    (candidate) => !candidate.availability.is_fresh || candidate.availability.observed_at === null,
  );

  return (
    <section aria-label={routing.title} className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
      <div className="flex flex-wrap items-center gap-2">
        <h2 className="font-bold">{routing.title}</h2>
        {data && (
          <Button size="small" variant="secondary" onClick={refresh}>
            {routing.refresh}
          </Button>
        )}
      </div>

      {isLoading && !data && (
        <p role="status" className="text-sm text-slate-600">
          {km.common.loading}
        </p>
      )}

      {!data && error && (
        <Alert>
          <p>{getErrorMessage(error)}</p>
          {!LOCKED_CODES.includes(error.code) && (
            <Button size="small" variant="secondary" onClick={reload}>
              {km.common.tryAgain}
            </Button>
          )}
        </Alert>
      )}

      {data && (
        <div className="space-y-3">
          {error && (
            <Alert>
              <p>{getErrorMessage(error)}</p>
            </Alert>
          )}
          {submitted && <Alert tone="success">{submitted.message}</Alert>}
          {hasStale && !decision && (
            <Alert tone="warning">
              <p>{routing.staleHint}</p>
            </Alert>
          )}

          {decision ? (
            <div className="space-y-3">
              <div className="flex flex-wrap items-center gap-2">
                <h3 className="font-semibold">{supplierNameOf(data, decision.supplier)}</h3>
                <Badge>{routing.decisionStatuses[decision.status] ?? decision.status}</Badge>
              </div>
              {decision.outcome_code && (
                <Alert tone={OUTCOME_TONES[decision.outcome_code] ?? 'warning'}>
                  <p>{routing.outcome[decision.outcome_code] ?? routing.outcome.failed}</p>
                </Alert>
              )}
              <DetailList
                rows={[
                  [routing.labels.supplier, supplierNameOf(data, decision.supplier)],
                  [routing.labels.supplierSku, decision.supplier_sku],
                  [routing.cost, `${formatUsd(decision.cost_usd)} ${decision.currency}`],
                  [routing.margin, formatUsd(decision.expected_margin_usd)],
                  [routing.labels.consentNote, decision.customer_consent_note],
                  [routing.labels.approvedBy, decision.approved_by],
                  [routing.labels.approvedAt, formatKhTime(decision.approved_at)],
                ]}
              />
            </div>
          ) : !data.eligibility.eligible ? (
            <Alert tone="warning">
              <p className="font-semibold">{routing.notEligible}</p>
              <ul className="list-inside list-disc">
                {(data.eligibility.reasons ?? []).map((reason) => (
                  <li key={reason}>{routing.reasons[reason] ?? routing.ineligibleLabel}</li>
                ))}
              </ul>
            </Alert>
          ) : candidates.length === 0 ? (
            <p className="text-sm text-slate-600">{routing.noCandidates}</p>
          ) : (
            <div className="grid gap-3 md:grid-cols-2">
              {candidates.map((candidate) => {
                const reasons = candidate.ineligible_reasons ?? [];
                const disabled = !candidate.eligible || candidate.is_preferred;
                const availability = candidate.availability;

                return (
                  <article
                    key={candidate.mapping_id}
                    aria-label={candidate.supplier.name}
                    className="flex flex-col gap-3 rounded-xl border border-slate-200 p-3"
                  >
                    <div className="flex flex-wrap items-center gap-2">
                      <h3 className="font-bold">{candidate.supplier.name}</h3>
                      {candidate.is_preferred && <Badge variant="secondary">{routing.preferred}</Badge>}
                      <Badge variant={HEALTH_VARIANTS[candidate.health] ?? 'outline'}>
                        {routing.health}: {routing.healthValues[candidate.health] ?? candidate.health}
                      </Badge>
                    </div>
                    <DetailList
                      rows={[
                        [routing.labels.supplierSku, candidate.supplier_sku],
                        [
                          routing.availability,
                          `${routing.availabilityValues[availability.status] ?? availability.status}${
                            availability.quantity === null ? '' : ` — ${routing.quantity(availability.quantity)}`
                          }`,
                        ],
                        [
                          routing.observedAt,
                          availability.is_fresh
                            ? `${formatKhTime(availability.observed_at) ?? ''} — ${routing.fresh(availability.fresh_minutes)}`
                            : routing.stale(availability.fresh_minutes),
                        ],
                        [routing.cost, `${formatUsd(candidate.cost_usd)} ${candidate.currency}`],
                        [routing.margin, formatUsd(candidate.expected_margin_usd)],
                        [routing.delivery, routing.deliveryValues[candidate.delivery.notice_code]],
                        [routing.verifiedAt, formatKhTime(candidate.mapping.verified_at)],
                      ]}
                    />
                    {candidate.delivery.requires_customer_consent && (
                      <p className="text-sm font-semibold text-amber-900">{routing.consentNeeded}</p>
                    )}
                    {reasons.length > 0 && (
                      <ul className="list-inside list-disc text-sm text-red-800">
                        {reasons.map((reason) => (
                          <li key={reason}>{routing.ineligible[reason] ?? routing.ineligibleLabel}</li>
                        ))}
                      </ul>
                    )}
                    <div className="mt-auto">
                      <Button
                        size="small"
                        variant={candidate.is_preferred ? 'secondary' : 'primary'}
                        disabled={disabled}
                        onClick={() => setSelected(candidate)}
                      >
                        {candidate.is_preferred ? routing.preferred : routing.choose} {candidate.supplier.name}
                      </Button>
                    </div>
                  </article>
                );
              })}
            </div>
          )}
        </div>
      )}

      {selected && data && (
        <RoutingConfirmModal
          order={data.order}
          candidate={selected}
          onClose={() => setSelected(null)}
          onSubmitted={handleSubmitted}
        />
      )}
    </section>
  );
}
