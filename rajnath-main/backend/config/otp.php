<?php

/*
 * One-time sign-in codes (App\Domain\Identity\Otp\OtpService).
 *
 * SMS costs money per message, so SMS codes have budgets on top of the per-destination and
 * per-IP limits: for the whole site, for numbers outside India, and per country calling code.
 * When a budget is used up the code is refused and the customer is asked to use email.
 */
return [
    // Wrong codes for one email / number across all its codes, before sign-in to it is paused.
    'failed_per_destination_hour' => (int) env('OTP_FAILED_PER_DESTINATION_HOUR', 10),
    'failed_per_destination_day' => (int) env('OTP_FAILED_PER_DESTINATION_DAY', 20),

    // SMS budgets (codes sent, including resends).
    'sms_per_hour' => (int) env('OTP_SMS_PER_HOUR', 300),
    'sms_per_day' => (int) env('OTP_SMS_PER_DAY', 2000),
    'sms_international_per_hour' => (int) env('OTP_SMS_INTERNATIONAL_PER_HOUR', 40),
    'sms_per_country_hour' => (int) env('OTP_SMS_PER_COUNTRY_HOUR', 15),

    // Calling codes that may receive SMS codes, comma separated ("91,44,1"); "*" allows every country.
    // Numbers from other countries get their code by email instead.
    'sms_countries' => (string) env('OTP_SMS_COUNTRIES', '*'),
];
