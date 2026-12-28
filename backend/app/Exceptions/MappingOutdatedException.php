<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * The package has another SKU than the one that the admin has checked.
 */
class MappingOutdatedException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('MAPPING_OUTDATED', 409, 'The SKU of this package has changed. Load the mapping again.');
    }
}
