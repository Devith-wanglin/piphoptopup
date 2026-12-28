<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;

class RoutingCandidateInvalidException extends ApiException implements ShouldntReport
{
    public function __construct(string $message = 'The chosen supplier is not a verified mapping of this package.')
    {
        parent::__construct('ROUTING_CANDIDATE_INVALID', 422, $message);
    }
}
