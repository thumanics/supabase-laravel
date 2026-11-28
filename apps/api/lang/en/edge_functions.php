<?php

return [
    'disabled' => 'Edge functions are not enabled on this installation.',
    'not_found' => 'Function not found.',
    'unauthorized' => 'This function needs a signed-in user or an API key of the project.',
    'unreachable' => 'The edge runtime cannot be reached.',
    'timeout' => 'The function did not answer in time.',
    'storage' => 'The code of the function could not be written: :reason',
    'reserved' => 'This name is reserved.',
    'slug' => 'A function name is letters, digits, "-" and "_", starting with a letter or a digit (63 characters at most).',
    'path' => 'The path :path is not accepted (a relative path of plain names, no "..", no hidden file).',
    'extension' => 'The file :path does not have an accepted extension.',
    'duplicate' => 'The file :path is listed twice.',
    'too_large' => 'The files of a function may weigh :max bytes at most.',
    'entrypoint' => 'The entry point :path is not one of the files.',
    'confirm' => 'Name the function again (confirm) to delete it.',
    'relay_secret_required' => 'In multi-project mode, edge functions need FUNCTIONS_RELAY_SECRET (the same value on the API and on the runtime).',
    'invalid_path' => 'The path after the name of the function may not contain a "." or ".." segment.',
];
