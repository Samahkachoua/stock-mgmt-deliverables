<?php

// Settings › Announcements and the banner at the top of every page.
return [
    'heading' => 'Announcements',
    'description' => 'Messages shown at the top of every page between a start and an end time. Users can close one; it shows again the next time they sign in.',
    'add' => 'Add announcement',
    'new_heading' => 'New announcement',
    'edit_heading' => 'Edit “:name”',
    'search' => 'Search by title or message…',
    'empty_title' => 'No announcements yet',
    'empty' => 'Use “Add announcement” to tell users about a closure, a change or good news.',
    'empty_read_only' => 'Announcements added by an administrator appear here.',
    'delete' => 'Delete announcement',
    'added' => 'Announcement “:name” was added.',
    'updated' => 'Announcement “:name” was saved.',
    'deleted' => 'Announcement “:name” was deleted.',

    'languages' => 'Languages',
    'language' => [
        'en' => 'English',
        'ar' => 'العربية',
        'fr' => 'Français',
    ],
    'language_has_errors' => 'This language has fields that need attention.',
    'optional_language' => 'Optional. When empty, users in this language see the English text.',
    'title' => 'Title',
    'body' => 'Message',
    'style' => 'Style',
    'styles' => [
        'info' => 'Information',
        'important' => 'Important',
        'success' => 'Good news',
    ],
    'audience' => 'Show to',
    'audiences' => [
        'all' => 'Everyone',
        'staff' => 'Staff only',
        'customers' => 'Customer users',
    ],
    'customer' => 'Which customer',
    'all_customers' => 'All customers',
    'starts_at' => 'Starts',
    'ends_at' => 'Ends',
    'time_zone_hint' => 'Company time (:zone).',
    'preview' => 'Preview',
    'preview_title' => 'Your title',
    'preview_body' => 'Your message appears here.',
    'states' => [
        'scheduled' => 'Scheduled',
        'active' => 'Showing',
        'ended' => 'Ended',
    ],

    'errors' => [
        'title_required' => 'Enter a title in English.',
        'body_required' => 'Enter a message in English.',
        'starts_required' => 'Choose when it starts.',
        'ends_required' => 'Choose when it ends.',
        'date_format' => 'Choose a date and a time.',
        'ends_after_starts' => 'The end must be after the start.',
    ],

    'banner' => [
        'label' => 'Announcement',
        'close' => 'Close announcement: :title',
        'close_short' => 'Close',
        'more' => '{1} Show 1 more announcement|[2,*] Show :count more announcements',
        'less' => 'Show fewer',
    ],
];
