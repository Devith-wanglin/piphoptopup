<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * We have not asked the gateway, because it only allows a number of requests per minute. Nothing is broken: the order is asked
 * about again a little later.
 */
class PaymentRateLimitedException extends PaymentGatewayException {}
