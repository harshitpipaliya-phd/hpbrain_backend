<?php

/*
 * Where automated operational alerts (Knowledge Graph sync health, scheduler
 * watchdogs, etc.) go. Mirrors next_lms_erp's and hp_erp's config/alerts.php.
 */
return [
    'ops_recipient' => env('OPS_ALERT_EMAIL'),
];
