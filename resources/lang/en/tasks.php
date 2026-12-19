<?php

declare(strict_types=1);

return [
    'local_actor_required' => 'Sign in with a compatible local account to work with tasks.',
    'enrichment_failed' => 'Optional task details could not be loaded.',
    'invalid_extensions' => 'Provide valid named extension inputs within the supported size.',
    'unhandled_extensions' => 'The supplied task extensions could not all be saved.',
    'invalid_title' => 'Enter a title of up to 255 characters.',
    'invalid_description' => 'Enter a valid task description within the supported size.',
    'invalid_date' => 'Enter a valid task date in YYYY-MM-DD format.',
    'reopen_required' => 'Reopen this task before changing its details or assignment.',
    'invalid_query_extension' => 'A task list extension returned an invalid query contribution.',
    'unhandled_query_extension' => 'A requested task list filter or sort is unavailable.',
    'list_query_failed' => 'The task list could not be loaded.',
    'query_projection_collision' => 'Task enrichment supplied a field already selected by the list query.',
    'invalid_filters' => 'Provide valid task filters, sorting and pagination.',
    'invalid_account_key' => 'Provide an identifier matching the local account key type.',
    'ineligible_assignee' => 'Choose an active local account for this task.',
    'invalid_transition' => 'This task cannot move directly to the requested status.',
    'transaction_required' => 'Task changes must run inside a database transaction.',
    'audit_required' => 'Configure an audit recorder before changing tasks.',
    'change_not_saved' => 'The task change could not be saved.',
    'notification_failed' => 'A task notification failed after the task was saved.',
    'incompatible_account_schema' => 'The default task migration requires compatible BigInt account keys on the task connection.',
    'invalid_pagination_configuration' => 'Set task pagination to a positive default and a maximum of up to 100.',
];
