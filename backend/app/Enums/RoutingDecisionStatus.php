<?php

declare(strict_types=1);

namespace App\Enums;

enum RoutingDecisionStatus: string
{
    // Saved before the supplier is called. Active.
    case Approved = 'approved';
    // The supplier accepted the order (it may still be delivering). Active.
    case Submitted = 'submitted';
    // A timeout or unclear answer after a claim: never retry blindly. Active until an admin reconciles.
    case ReconciliationRequired = 'reconciliation_required';
    // The supplier clearly refused the order. Finished: the order stays with an admin.
    case Refused = 'refused';
    // The supplier was never called, for example because its settings broke after approval. Finished.
    case Failed = 'failed';

    /**
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return [self::Approved->value, self::Submitted->value, self::ReconciliationRequired->value];
    }
}
