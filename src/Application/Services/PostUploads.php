<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use App\Application\Media\Services\MediaFileReleaserInterface;
use Modules\Forum\Application\Content\Nodes\ImageNode;
use Modules\Forum\Application\Content\Rendering\DocumentRenderer;

/**
 * The images uploaded for a post, when what it said goes for good (forum#184).
 */
final readonly class PostUploads
{
    public function __construct(
        private DocumentRenderer $documents,
        private MediaFileReleaserInterface $files,
    ) {}

    /**
     * The files uploaded to the forum that a document shows. The copies of images from other sites
     * are left out: they are nobody's, and are found again by the address they came from.
     *
     * @param  array<array-key, mixed>  $document
     * @return list<string>
     */
    public function in(array $document): array
    {
        $image = (new ImageNode)->name();
        $paths = array_map(ImageNode::storedPath(...), $this->documents->attributesOf($document, [$image])[$image] ?? []);

        return array_values(array_filter($paths, static fn (?string $path): bool => $path !== null && str_starts_with($path, ImageNode::FOLDER)));
    }

    /**
     * Lets go of them once the transaction commits: the core deletes the ones nothing shows any more.
     *
     * @param  list<string>  $paths
     */
    public function release(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            $this->files->release($path);
        }
    }
}
