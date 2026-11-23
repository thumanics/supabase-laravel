<?php

return [
    'invalid_name' => 'The secret name is invalid (letters, digits, ". _ : -", 2 to 159 characters).',
    'empty_value' => 'The secret value is required.',
    'not_found' => 'Secret not found.',
    'in_use' => 'This secret is used by a platform component: detach it first.',
    'unknown_version' => 'This version no longer exists.',
    'undecryptable' => 'This secret cannot be decrypted with the current master key.',
    'pat_created_title' => 'New access token created',
    'pat_created' => 'The access token :name was created on your account. If this was not you, revoke it in Settings > Security.',
    'pat_revoked_title' => 'Access tokens revoked',
    'pat_revoked' => '{1} :count access token of your account was revoked after a change of your account security. Create a new one if you still need it.|[2,*] :count access tokens of your account were revoked after a change of your account security. Create new ones if you still need them.',
    'pat_invalid_token' => 'Invalid or revoked access token.',
    'pat_token_expired' => 'This access token has expired.',
    'pat_ip_not_allowed' => 'This token is not allowed from this IP address.',
    'pat_rate_limited' => 'Too many requests for this access token.',
    'pat_insufficient_scope' => 'This access token does not have the scope this request needs.',
    'pat_user_blocked' => 'Your account is blocked.',
    'impersonation_forbidden' => 'Refused during a “view as” session.',
];
