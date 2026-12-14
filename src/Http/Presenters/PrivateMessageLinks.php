<?php

declare(strict_types=1);

namespace Modules\Forum\Http\Presenters;

use App\Application\Messaging\Services\MessagingLinksInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * «Escribir un mensaje privado» next to the author of each post (forum#88): the core's page that
 * starts a private conversation with that person (forum#177), only when the core says the reader
 * could start it now. The core decides alike for the site setting, a block, a profile the reader
 * may not see and an impersonation, so none of them is told apart. Posts that show no person (the
 * forum's own account, a character's hidden author) and posts not shown get none. One question to
 * the core per page.
 */
final readonly class PrivateMessageLinks
{
    public function __construct(
        private MessagingLinksInterface $links,
    ) {}

    /**
     * Adds `messageUrl` to each presented post.
     *
     * @param  list<array<string, mixed>>  $posts
     * @return list<array<string, mixed>>
     */
    public function withMessageLinks(array $posts, ?Authenticatable $reader): array
    {
        $urls = $reader instanceof Authenticatable ? $this->urlsFor($reader, $posts) : [];

        return array_map(static function (array $post) use ($urls): array {
            $authorId = is_string($post['authorId'] ?? null) ? strtolower($post['authorId']) : null;

            return [
                ...$post,
                'messageUrl' => ($post['status'] ?? null) === 'visible' && $authorId !== null ? ($urls[$authorId] ?? null) : null,
            ];
        }, $posts);
    }

    /**
     * The core's links for the authors of the visible posts, keyed by account id in lower case.
     *
     * @param  list<array<string, mixed>>  $posts
     * @return array<string, string>
     */
    private function urlsFor(Authenticatable $reader, array $posts): array
    {
        $readerId = strtolower((string) $reader->getAuthIdentifier());
        $authors = [];
        foreach ($posts as $post) {
            $authorId = is_string($post['authorId'] ?? null) ? strtolower($post['authorId']) : null;
            if (($post['status'] ?? null) === 'visible' && $authorId !== null && $authorId !== $readerId) {
                $authors[$authorId] = true;
            }
        }

        $urls = [];
        // A page never holds more authors than the core takes at once; chunked all the same
        foreach (array_chunk(array_keys($authors), MessagingLinksInterface::MAX_IDS) as $chunk) {
            foreach ($this->links->startUrlsFor($reader, $chunk) as $authorId => $url) {
                if (is_string($url)) {
                    $urls[strtolower($authorId)] = $url;
                }
            }
        }

        return $urls;
    }
}
