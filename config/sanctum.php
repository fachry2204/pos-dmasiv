<?php

return [
    /*
     | Login tokens expire after this many minutes (default 12 hours). Staff sign in again after a shift.
     | Override with SANCTUM_EXPIRATION_MINUTES in .env.
     */
    'expiration' => (int) env('SANCTUM_EXPIRATION_MINUTES', 720),
];
