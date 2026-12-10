<?php

return [
    'console' => [
        'platform_trail_unavailable' => 'The platform audit trail cannot be written, so the operation was not run. Check the privileges of horarios_platform on platform_audit_logs and the platform connection, then try again.',
        'platform_trail_finish_failed' => 'The operation was run, but its closing row could not be written to the platform audit trail. What was done is not undone: check the trail and the technical log (audit.write_failed).',
        'platform_trail_in_transaction' => 'The platform trail row must be committed before the operation, outside an open transaction of the platform connection.',
        'queue_command_vetoed' => '":command" is vetoed: it acts on every organization without leaving a platform audit trail. Use ":alternative" instead, which is audited.',
    ],
];
