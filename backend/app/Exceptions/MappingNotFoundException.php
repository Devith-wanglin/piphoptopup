<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class MappingNotFoundException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('MAPPING_NOT_FOUND', 404, 'Mapping not found');
    }
}
