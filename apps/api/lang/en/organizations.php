<?php

return [
    'console' => [
        'option_required' => 'Missing --organization=<public_id>: this command works with organization data and has no default organization.',
        'invalid_format' => 'The --organization value is not a valid public identifier.',
        'not_found' => 'No organization exists with that public identifier.',
        'resolver_unavailable' => 'The organization resolver connection cannot be used: it does not connect or does not use the expected role (horarios_resolver with BYPASSRLS). Check DB_RESOLVER_USERNAME and DB_RESOLVER_PASSWORD of the process running the command and that the database is reachable.',
    ],
    'scheduler' => [
        'platform_without_bypassrls' => 'The platform connection does not have BYPASSRLS: enumerating organizations would silently return zero rows. Check DB_PLATFORM_USERNAME and DB_PLATFORM_PASSWORD of the scheduler.',
        'dispatch_failed' => 'Per-organization dispatch failed for :failed organization(s); dispatched to :dispatched.',
    ],
    'queue' => [
        'confirm' => 'The pending and failed jobs of the organization will be deleted. Continue?',
        'cancelled' => 'Purge cancelled: nothing was deleted.',
        'reserved_skipped' => 'Skipped :count jobs reserved by a worker (use --include-reserved to delete them too).',
        'unattributable' => 'There are :count jobs with no attributable organization (payload that is not JSON or lacks organization_id): the purge only covers what is stamped with the organization.',
        'purged' => 'Purge finished: :jobs pending jobs and :failed_jobs failed jobs deleted.',
    ],
];
