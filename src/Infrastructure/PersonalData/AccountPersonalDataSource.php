<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * A source of the forum (forum#184). The forum keeps no guests nor addresses: everything it keeps
 * of a person hangs from their account, so an address without one finds nothing here. The forum's
 * own account is a bot of the core, which never anonymizes one.
 */
abstract class AccountPersonalDataSource implements PersonalDataSourceInterface
{
    final public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();

        return $userId === null ? PersonalDataExportDTO::nothing() : $this->exportForAccount($userId);
    }

    final public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();

        return $userId === null ? PersonalDataErasureDTO::erased() : $this->eraseForAccount($userId);
    }

    /**
     * Anonymized accounts something of which is still here: anonymized before the forum erased it,
     * or written by a request that was on its way. An account eraseFor() went over is
     * never one of them again.
     *
     * @return list<string>
     */
    abstract public function accountsLeftBehind(): array;

    /** @param  string  $userId  in lower case */
    abstract protected function exportForAccount(string $userId): PersonalDataExportDTO;

    /** @param  string  $userId  in lower case */
    abstract protected function eraseForAccount(string $userId): PersonalDataErasureDTO;
}
