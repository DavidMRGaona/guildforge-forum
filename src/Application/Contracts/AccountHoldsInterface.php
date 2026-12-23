<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Contracts;

/**
 * Keeps accounts from being erased while something that names them is written (forum#184).
 */
interface AccountHoldsInterface
{
    /**
     * Holds the accounts' rows until the transaction ends, so none of them is anonymized meanwhile,
     * and tells which ones already are. Called inside a transaction and before any lock of the
     * forum's own rows: an erasure holds the account first too, so neither waits for the other.
     *
     * @param  list<string|null>  $accountIds
     * @return list<string> the anonymized ones, in lower case
     */
    public function hold(array $accountIds): array;
}
