<?php

return [
    'identity' => [
        'name' => env('CLINIC_NAME', 'SEDEMED'),
        'short_name' => env('CLINIC_SHORT_NAME', 'SEDEMED'),
        'description' => env(
            'CLINIC_DESCRIPTION',
            'Atención médica y gestión de citas desde un portal claro y seguro.'
        ),
    ],

    'contact' => [
        'phone' => env('CLINIC_PHONE') ?: '+591 78778387',
        'whatsapp' => env('CLINIC_WHATSAPP') ?: '59178778387',
        'email' => env('CLINIC_EMAIL') ?: env('MAIL_FROM_ADDRESS', 'clinicaprivada2027@gmail.com'),
        'address' => env('CLINIC_ADDRESS') ?: 'Av. Arce, Zona Central',
        'city' => env('CLINIC_CITY') ?: 'La Paz, Bolivia',
    ],

    'hours' => [
        'weekdays' => env('CLINIC_HOURS_WEEKDAYS') ?: '07:00 – 21:30',
        'saturday' => env('CLINIC_HOURS_SATURDAY') ?: '07:00 – 21:30',
        'sunday' => env('CLINIC_HOURS_SUNDAY') ?: '09:00 – 13:00',
    ],

    'features' => [
        'google_oauth' => env('CLINIC_GOOGLE_OAUTH_ENABLED', false),
        'google_client_id' => env('GOOGLE_CLIENT_ID'),
        'google_client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'google_redirect_uri' => env('GOOGLE_REDIRECT_URI', 'http://127.0.0.1:8000/auth/google/callback'),
        'email_verification' => env('CLINIC_EMAIL_VERIFICATION_ENABLED', false),
    ],

];
