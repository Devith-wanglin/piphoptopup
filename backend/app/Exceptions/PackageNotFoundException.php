<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class PackageNotFoundException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('PACKAGE_NOT_FOUND', 404, 'Package is not available');
    }
}
