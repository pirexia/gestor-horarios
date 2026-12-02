<?php

return [
    'console' => [
        'option_required' => 'Missing --organization=<public_id>: this command works with organization data and has no default organization.',
        'invalid_format' => 'The --organization value is not a valid public identifier.',
        'not_found' => 'No organization exists with that public identifier.',
        'resolver_unavailable' => 'The organization public identifier cannot be resolved yet: the organizations table arrives with step 0.8.',
    ],
];
