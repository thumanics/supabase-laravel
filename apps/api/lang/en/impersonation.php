<?php

return [
    'needs_session' => 'Viewing as a user is only possible from the application (browser session).',
    'nested' => 'A "view as" session is already open: end it before opening another one.',
    'self' => 'You cannot view the application as yourself.',
    'admin_target' => 'An administrator cannot be impersonated.',
    'blocked_target' => 'This account is blocked or suspended: it cannot be impersonated.',
    'denied' => 'This action is refused during a "view as" session.',
    'expired' => 'The "view as" session has expired. You are back on your own account.',
    'none' => 'No "view as" session is open.',
    'notification' => 'An administrator viewed the application with your account on :date, for support (duration: :minutes min).',
];
