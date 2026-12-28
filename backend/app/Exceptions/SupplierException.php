<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A supplier failure that may succeed when it is tried again.
 */
class SupplierException extends RuntimeException
{
    /**
     * @param  int|null  $retryAfterSeconds  how long the supplier asks us to wait. Null when it did not say that
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
