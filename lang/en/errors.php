<?php

// Error pages (403, 404, 419, 429, 500, 503) and the fixed unexpected-error message.
// The same keys must exist in lang/ar and lang/en (tests check it).
return [
    'back_to_dashboard' => 'Back to the dashboard',

    // Shown for any unexpected error on a form (App\Exceptions\UnexpectedErrorHandling).
    'unexpected' => 'An unexpected error occurred while carrying out the operation. Please try again, and if the problem continues, contact the administrator.',

    '403' => [
        'title' => 'Not authorized',
        'message' => 'You do not have permission to do this. Contact the system administrator if you need it.',
    ],
    '404' => [
        'title' => 'Page not found',
        'message' => 'The requested record or page does not exist.',
    ],
    '419' => [
        'title' => 'Page expired',
        'message' => 'Your session has expired. Reload the page and try again.',
    ],
    '429' => [
        'title' => 'Too many requests',
        'message' => 'Too many requests were sent in a short time. Wait a moment, then try again.',
    ],
    '500' => [
        'title' => 'An unexpected error occurred',
        'message' => 'The operation was not completed because of an internal error, which has been logged for review. Try again, and if the error happens again, contact the system administrator.',
    ],
    '503' => [
        'title' => 'Service temporarily unavailable',
        'message' => 'The system is under maintenance. Try again shortly.',
    ],
];
