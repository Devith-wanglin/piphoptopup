<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The supplier has clearly refused an order for a reason of its own, such as an empty stock or our empty wallet there. Another
 * supplier can deliver it. A problem with the account of the customer is never one of these.
 */
class RouteUnavailableException extends PermanentSupplierException {}
