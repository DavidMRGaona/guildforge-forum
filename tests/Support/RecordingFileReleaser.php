<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Support;

use App\Application\Media\Services\MediaFileReleaserInterface;

/**
 * Notes the files let go of, instead of queueing their check.
 */
final class RecordingFileReleaser implements MediaFileReleaserInterface
{
    /** @var list<string> */
    public array $released = [];

    public function release(string $storedPath): void
    {
        $this->released[] = $storedPath;
    }
}
