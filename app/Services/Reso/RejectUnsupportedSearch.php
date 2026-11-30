<?php

namespace App\Services\Reso;

use Flat3\Lodata\Exception\Protocol\BadRequestException;

trait RejectUnsupportedSearch
{
    protected function assertValidSearch(): void
    {
        throw new BadRequestException(
            'search_not_supported',
            'The $search query option is not supported. Use $filter instead.'
        );
    }
}