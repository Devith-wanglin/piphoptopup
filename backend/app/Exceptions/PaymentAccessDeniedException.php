<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The gateway does not accept our token or our server address. No payment is found until an admin fixes it.
 */
class PaymentAccessDeniedException extends PaymentGatewayException {}
