<?php

return [
    'subject' => env('WEBPUSH_SUBJECT', 'mailto:noreply@example.com'),
    'public_key' => env('WEBPUSH_PUBLIC_KEY'),
    'private_key' => env('WEBPUSH_PRIVATE_KEY'),
    'approval_minutes' => 10,
    'pairing_minutes' => 10,
];
