<?php
return [
    'days_ahead' => (int) env('BOOKING_DAYS_AHEAD', 3),
    'notice_minutes' => (int) env('BOOKING_NOTICE_MINUTES', 60),
    'interval_minutes' => 60,
    'slot_minutes' => 15,
    'contact_whatsapp' => preg_replace('/\D+/', '', (string) env('BOOKING_CONTACT_WHATSAPP', '51993819799')),
];
