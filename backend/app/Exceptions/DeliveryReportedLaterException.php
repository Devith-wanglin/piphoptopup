<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Not a failure: the supplier has accepted the order and tells us the result by itself. So FulfillOrderJob ends here,
 * and the order stays in `processing` until the report arrives.
 */
class DeliveryReportedLaterException extends DeliveryPendingException {}
