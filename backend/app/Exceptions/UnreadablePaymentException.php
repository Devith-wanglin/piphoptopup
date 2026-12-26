<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The gateway said something about one order that we do not understand, for example "paid" without an amount. Its customer
 * may have paid. The other orders can still be checked.
 */
class UnreadablePaymentException extends RuntimeException {}
