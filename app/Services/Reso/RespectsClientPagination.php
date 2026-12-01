<?php

namespace App\Services\Reso;

use Flat3\Lodata\Controller\Transaction;
use Flat3\Lodata\Transaction\MetadataContainer;

trait RespectsClientPagination
{
    protected function getTargetPageSize(Transaction $transaction)
    {
        $requestedTop = $this->getTop()->getValue();

        if ($requestedTop !== null && (int) $requestedTop === 0) {
            return 0;
        }

        return parent::getTargetPageSize($transaction);
    }

    public function addTrailingMetadata(
        Transaction $transaction,
        MetadataContainer $metadata,
        string $resourceUrl
    ) {
        parent::addTrailingMetadata(
            $transaction,
            $metadata,
            $resourceUrl
        );

        if (! isset($metadata['nextLink'])) {
            return;
        }

        $queryParams = $transaction->getQueryParams();

        $requestedTop = $queryParams['$top']
            ?? $queryParams['top']
            ?? null;

        $nextLink = $metadata['nextLink'];

        $pageSize = (int) $transaction
            ->getTop()
            ->getValue();

        if ($requestedTop !== null) {
            $remaining = (int) $requestedTop - $pageSize;

            if ($remaining <= 0) {
                unset($metadata['nextLink']);

                return;
            }
        }

        $parts = explode('?', $nextLink, 2);

        if (count($parts) !== 2) {
            return;
        }

        $parameters = explode('&', $parts[1]);
        $updatedParameters = [];

        foreach ($parameters as $parameter) {
            $name = rawurldecode(
                explode('=', $parameter, 2)[0]
            );

            if (in_array($name, ['$top', 'top'], true)) {
                continue;
            }

            $updatedParameters[] = $parameter;
        }

        if ($requestedTop !== null) {
            $updatedParameters[] = '%24top='.$remaining;
        }

        $metadata['nextLink'] = $parts[0]
            .'?'
            .implode('&', $updatedParameters);
    }
}
