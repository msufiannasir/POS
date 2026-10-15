<?php
return [
    'twilio' => [
        'sid'   => env('TWILIO_SID'),
        'token' => env('TWILIO_TOKEN'),
        'from'  => env('TWILIO_FROM'),
    ],
    'nexmo' => [
        'key'    => env('NEXMO_KEY'),
        'secret' => env('NEXMO_SECRET'),
        'from'   => env('NEXMO_FROM'),
    ],
    'infobip' => [
        'base_url'    => env('base_url'),
        'api_key'     => env('api_key'),
        'sender_from' => env('sender_from'),
    ],
    'stripe' => [
        'key'    => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
    ],
];
