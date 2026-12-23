<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Not a failure: the supplier has accepted the order and has not delivered it yet. FulfillOrderJob asks again later.
 */
class DeliveryPendingException extends SupplierException {}
