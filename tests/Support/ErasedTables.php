<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Support;

/**
 * What the forum keeps about each person, table by table and column by column: the columns whose
 * rows go when the account is anonymized, the ones that keep a person's id on purpose, what people
 * write and where it is erased, and what holds nothing about anybody. The coverage test fails for
 * any table or column missing here, so a new one is never left out of a personal data source
 * (forum#184) by accident.
 */
final class ErasedTables
{
    /**
     * Rows that only mattered to the person: deleted when the account is anonymized.
     *
     * @return list<array{string, string}> table and column
     */
    public static function columns(): array
    {
        return [
            ['forum_post_likes', 'user_id'],
            ['forum_discussion_follows', 'user_id'],
            ['forum_category_follows', 'user_id'],
            ['forum_user_preferences', 'user_id'],
            ['forum_discussion_reads', 'user_id'],
            ['forum_category_reads', 'user_id'],
            ['forum_reports', 'reporter_id'],
            // A title only says something about the person while they have an account
            ['forum_member_titles', 'user_id'],
            // Only to tell them it shows again
            ['forum_moderation_told', 'user_id'],
        ];
    }

    /**
     * Columns that keep an account's id on purpose, and why. Their rows are conversation or
     * moderation history: the account shows its anonymous name wherever they are read.
     *
     * @return array<string, string> table.column => why
     */
    public static function kept(): array
    {
        return [
            'forum_discussions.author_id' => 'the conversation stays',
            'forum_posts.author_id' => 'the conversation stays',
            'forum_post_revisions.editor_id' => 'who changed somebody else\'s post (the person\'s own versions go)',
            'forum_moderation_log.moderator_id' => 'who decided',
            'forum_moderation_log.subject_user_id' => 'about whom, who is nobody any more',
            'forum_reports.resolved_by' => 'who decided',
            'forum_suspensions.user_id' => 'about whom, who is nobody any more',
            'forum_suspensions.suspended_by' => 'who decided',
            'forum_suspensions.lifted_by' => 'who decided',
            'forum_member_titles.moderator_id' => 'who gave somebody else a title (the row goes with the titled person)',
            'forum_characters.owner_id' => 'the ones that speak in a post stay, closed for good',
            'forum_dice_rolls.rolled_by' => 'the roll stays with its post',
            'forum_dice_rolls.revealed_by' => 'the roll stays with its post',
        ];
    }

    /**
     * What people write, and the source that exports it and takes it away (or what names somebody in it).
     *
     * @return array<string, string> table.column => source or why it stays
     */
    public static function written(): array
    {
        return [
            'forum_discussions.title' => 'forum.posts',
            'forum_posts.body' => 'forum.posts',
            'forum_posts.plain_text' => 'forum.posts',
            'forum_posts.hidden_reason' => 'forum.posts',
            'forum_post_revisions.body' => 'forum.posts',
            'forum_post_revisions.plain_text' => 'forum.posts',
            'forum_dice_rolls.expression' => 'forum.posts',
            'forum_embeds.author_name' => 'forum.posts',
            'forum_characters.name' => 'forum.characters',
            'forum_characters.description' => 'forum.characters',
            'forum_characters.portrait_path' => 'forum.characters',
            'forum_reports.reason' => 'one of a closed list',
            'forum_reports.note' => 'forum.reports',
            'forum_suspensions.reason' => 'forum.moderation',
            'forum_member_titles.title' => 'forum.moderation',
            'forum_moderation_log.reason' => 'forum.moderation',
            'forum_moderation_log.details' => 'forum.moderation',
        ];
    }

    /**
     * Texts and references that say nothing about a person, whatever they are called.
     *
     * @return array<string, string> table.column => what it holds
     */
    public static function aboutNobody(): array
    {
        return [
            'forum_categories.name' => 'written by the site',
            'forum_categories.slug' => 'written by the site',
            'forum_categories.description' => 'written by the site',
            'forum_categories.color' => 'written by the site',
            'forum_categories.icon' => 'written by the site',
            'forum_categories.system_key' => 'one of a closed list',
            'forum_categories.view_rule' => 'ids of roles, never of accounts',
            'forum_categories.write_rule' => 'ids of roles, never of accounts',
            'forum_categories.moderators' => 'ids of roles, never of accounts',
            'forum_categories.subject_type' => 'the publication it belongs to',
            'forum_categories.subject_id' => 'the publication it belongs to',
            'forum_categories.read_only_by' => 'one of a closed list',
            'forum_discussions.status' => 'one of a closed list',
            'forum_posts.status' => 'one of a closed list',
            'forum_discussion_topics.key' => 'the publication\'s topic',
            'forum_discussion_topics.label' => 'the publication\'s topic',
            'forum_subject_discussions.subject_type' => 'a publication',
            'forum_subject_discussions.subject_id' => 'a publication',
            'forum_subject_discussions.facts' => 'the state and title of a publication',
            'forum_discussion_follows.level' => 'one of a closed list',
            'forum_category_follows.origin' => 'one of a closed list',
            'forum_moderation_log.action' => 'one of a closed list',
            'forum_moderation_told.entry_id' => 'a decision of the history; the row goes with the person told',
            'forum_reports.resolution' => 'one of a closed list',
            'forum_dice_rolls.result' => 'dice',
            'forum_dice_rolls.error' => 'one of a closed list',
            'forum_post_references.kind' => 'one of a closed list',
            'forum_external_images.url_hash' => 'an image of another site',
            'forum_external_images.url' => 'an image of another site',
            'forum_external_images.path' => 'its copy',
            'forum_embeds.service' => 'a post of another service',
            'forum_embeds.embed_id' => 'a post of another service',
            'forum_embeds.title' => 'a post of another service',
            'forum_embeds.thumbnail_path' => 'a post of another service',
            'forum_embeds.details' => 'what its player needs',
        ];
    }
}
