<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class SupplierNotFoundException extends ApiException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('SUPPLIER_NOT_FOUND', 404, 'Supplier not found');
    }
}
