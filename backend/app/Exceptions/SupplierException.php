<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A supplier failure that may succeed when it is tried again.
 */
class SupplierException extends RuntimeException {}
