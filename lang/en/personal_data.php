<?php

declare(strict_types=1);

// What people read in the copy of their data, and what an erasure leaves in place of theirs (forum#184)
return [
    'removed' => '[data removed]',

    'values' => [
        'none' => 'None',
        'yes' => 'Yes',
        'no' => 'No',
    ],

    'places' => [
        'discussion' => 'Discussion no. :number: :title',
        'discussion_number' => 'Discussion no. :number',
        'unknown_discussion' => 'Discussion without a number',
        'unknown_category' => 'Category you can no longer see',
        'post' => ':place, post no. :number',
    ],

    'posts' => [
        'label' => 'Forum discussions and posts',
        'category' => 'The discussions and posts you have written, with their earlier versions, images and dice rolls',
        'purpose' => 'Letting you take part in the forum\'s conversations. When your data is erased, what other people read stays without your name, so that their conversations are not left with gaps',
        'discussions_record' => 'Discussions you have started',
        'removed_title' => 'Title removed',
        'others_quote' => '[quote from someone else]',
        'mention' => '[person mentioned]',
        'fields' => [
            'written_at' => 'Written on',
            'status' => 'Status',
            'text' => 'Text',
            'character' => 'As the character',
            'images' => 'Images',
            'edited_at' => 'Edited on',
            'edited_by_moderation' => 'Edited by the moderators',
            'hidden_reason' => 'Reason it was hidden',
            'earlier_version' => 'Earlier version, from :date',
        ],
        'statuses' => [
            'visible' => 'Visible',
            'hidden' => 'Hidden by the moderators',
            'pending' => 'Awaiting approval',
            'deleted' => 'Deleted by you',
        ],
    ],

    'characters' => [
        'label' => 'Forum characters',
        'category' => 'Your characters, with their name, description and portrait',
        'purpose' => 'Letting you write in the forum as one of your characters',
        'record' => 'Character :name',
        'unnamed' => 'Unnamed character',
        'fields' => [
            'description' => 'Description',
            'portrait' => 'Portrait',
            'created_at' => 'Created on',
            'retired_at' => 'Retired on',
        ],
    ],

    'activity' => [
        'label' => 'Forum activity and preferences',
        'category' => 'The likes you have given, what you follow, how far you have read and your preferences',
        'purpose' => 'Showing you what you have not read and notifying you about what you follow',
        'auto_follow' => 'Follow the discussions you write in',
        'read_through' => 'Up to post no. :number, on :date',
        'levels' => [
            'following' => 'You have followed it since :date',
            'normal' => 'You stopped following it on :date',
        ],
        'records' => [
            'likes' => 'Posts you like',
            'followed_discussions' => 'Discussions you follow',
            'read_discussions' => 'Discussions you have read',
            'followed_categories' => 'Categories you follow',
            'read_categories' => 'Categories you marked as read',
            'preferences' => 'Forum preferences',
        ],
    ],

    'period' => [
        'days' => '{1} :count day|[2,*] :count days',
        'years' => '{1} :count year|[2,*] :count years',
    ],

    'reports' => [
        'label' => 'Forum reports',
        'made' => 'The reports you have made, with their reason and your note',
        'made_purpose' => 'Letting the moderators review the reported posts',
        'received' => 'Any reports other people have made about your posts',
        'received_purpose' => 'Letting the moderators review the reported posts. They are not in your copy, which does not even say whether there are any, to protect whoever reports',
        'kept' => [
            'until' => 'A report is kept until it is settled, and for :period after',
            'no_end' => 'Reports are kept with no end date',
            'unknown' => 'How long reports are kept cannot be told right now',
        ],
        'record' => 'Report you made',
        'fields' => [
            'reason' => 'Reason',
            'note' => 'Your note',
            'created_at' => 'Date',
        ],
    ],

    'moderation' => [
        'label' => 'Forum moderation',
        'category' => 'Your suspensions, your title and what the moderators have done with your discussions, posts and characters',
        'purpose' => 'Keeping the forum a respectful place and being able to review the moderators\' decisions. Reasons you were not told about are not in your copy, because they may name other people',
        'told_purpose' => 'Knowing whom to tell when something that was hidden shows again',
        'done' => 'What you have done when moderating the forum',
        'done_purpose' => 'Knowing who made each moderation decision',
        'removed_reason' => 'Reason removed',
        'removed_details' => 'Texts removed when the account was anonymized',
        'no_end' => 'No end date',
        'happened' => ':action, on :date',
        'other_action' => 'Another action',
        'told' => 'You were told',
        'told_reason' => 'Reason: :reason',
        'with_reason' => 'With a written reason',
        'without_reason' => 'Without a written reason',
        'done_by_you' => 'Done by you',
        'kept' => [
            'until' => 'Kept until :day',
            'no_end' => 'Kept with no end date',
            'unknown' => 'Until when it is kept cannot be told right now',
            'suspended' => 'Kept while the suspension is in force, and for :period after',
            'hidden' => 'Kept until :day, or longer while it stays hidden',
        ],
        'records' => [
            'title' => 'Your title in the forum',
            'suspension' => 'Forum suspension',
            'told' => 'Moderation notices you were sent',
            'about_you' => 'Decisions about your discussions, posts and characters',
            'done_by_you' => 'What you did when moderating',
        ],
        'fields' => [
            'title' => 'Title',
            'since' => 'Since',
            'reason' => 'Reason',
            'starts_at' => 'From',
            'ends_at' => 'Until',
            'lifted_at' => 'Lifted on',
            'kept' => 'Retention',
        ],
    ],
];
