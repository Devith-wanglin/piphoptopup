<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * A supplier failure that trying again cannot fix, such as wrong configuration.
 */
class PermanentSupplierException extends SupplierException {}
