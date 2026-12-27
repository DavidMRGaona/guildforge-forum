<?php

declare(strict_types=1);

namespace Modules\Forum\Application\DTOs;

/**
 * What somebody is told of a moderation decision about something they wrote (forum#222): never who decided
 * it, who reported it nor what the post said.
 */
final readonly class ModerationDecisionDTO
{
    /** A post moderation decided about, among the people a notice is about: emptying it forgets those notices */
    public const string POST = 'forum.post';

    /**
     * @param  string  $key  the text that says it, under `notices.moderated`
     * @param  string|null  $discussion  the title, when the person may still know it
     * @param  string|null  $reason  why; null when something is shown again, and always for whoever only wrote in a discussion somebody else started
     * @param  bool  $isGivenBack  whether something is shown again
     * @param  bool  $isOwn  whether it is about what the person wrote; false for a discussion of somebody else they wrote in
     * @param  string|null  $aboutId  the account it is about, when it is somebody else's discussion
     * @param  NoticeTitleDTO|null  $title  where the title was read, while the discussion exists
     */
    public function __construct(
        public string $key,
        public ?string $discussion,
        public ?string $reason,
        public bool $isGivenBack,
        public bool $isOwn,
        public ?string $aboutId,
        public ?string $postId,
        public string $path,
        public string $url,
        public bool $leadsToDiscussion,
        public ?NoticeTitleDTO $title = null,
    ) {}

    /**
     * The sentence that says what happened. It runs once per part of a mail, so the title comes as given.
     */
    public function sentence(string $discussion): string
    {
        return __('forum::messages.notices.moderated.'.($this->discussion === null ? 'untitled' : 'titled').'.'.$this->key, ['discussion' => $discussion]);
    }
}
