<?php

// Temporary (phase E-1): the Arabic interface keeps showing Laravel's
// default validation messages exactly as it did before Arabic became the
// default locale, i.e. the English ones in lang/en/validation.php. Forms
// that need Arabic text still pass their own messages to validate().
// Phase E-4 replaces this file with Arabic messages.
return require __DIR__.'/../en/validation.php';
