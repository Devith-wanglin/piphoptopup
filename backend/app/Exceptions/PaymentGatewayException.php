<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The payment gateway answers no request at the moment, so checking further orders is pointless.
 */
class PaymentGatewayException extends RuntimeException {}
