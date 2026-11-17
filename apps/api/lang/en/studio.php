<?php

return [
    'sql_writes_disabled' => 'SQL writes are switched off on this installation (STUDIO_SQL_WRITES).',
    'policy_writes_disabled' => 'Changing the policies is switched off on this installation (STUDIO_POLICY_WRITES).',
    'policy_table_unknown' => 'This table does not exist in the public schema.',
    'policy_unknown' => 'This policy does not exist.',
    'policy_expression' => 'The expression must hold no semicolon and no comment, and its parentheses must balance.',
    'backup_remote_key_missing' => 'The remote repository cannot be saved: BACKUP_SETTINGS_KEY is not set on the API. Set the same value on the API and on the database stack (openssl rand -hex 32).',
    'backup_remote_endpoint' => 'The endpoint is a host name, optionally followed by :port, without http(s):// and without a path.',
    'backup_remote_region' => 'The region holds letters, digits, hyphens and underscores only.',
    'backup_remote_bucket' => 'The bucket name has 3 to 63 lower case letters, digits, dots or hyphens, and starts and ends with a letter or a digit.',
    'backup_remote_path' => 'The path starts with / and holds letters, digits, dots, hyphens, underscores and slashes only.',
    'backup_remote_key_id' => 'The access key holds no space.',
    'backup_remote_secret' => 'The secret key holds no line break.',
    'backup_remote_secret_required' => 'The secret key is needed to switch the remote repository on.',
    'database_restore_disabled' => 'Restoring from the Studio is switched off on this installation (STUDIO_DATABASE_RESTORE).',
    'database_restore_confirm' => 'Type the word :word to confirm.',
    'database_restore_target_format' => 'The instant must be an ISO 8601 date and time with its offset (2026-11-17T10:00:00Z).',
    'database_restore_target_future' => 'The instant to restore to must be in the past.',
    'database_restore_no_backup' => 'No backup is known yet: nothing can be restored.',
    'database_restore_target_too_old' => 'No backup reaches that far back: the oldest instant that can be restored is :date.',
    'database_restore_running' => 'A restore is already pending or running.',
];
