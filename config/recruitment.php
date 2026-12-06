<?php

return [
    // Hosts a company may paste a Google Sheet link from.
    'sheet_hosts' => array_filter(array_map('trim', explode(',', (string) env('RECRUITMENT_SHEET_HOSTS', 'docs.google.com')))),
    // Only for local testing against a plain CSV server.
    'sheet_allow_http' => (bool) env('RECRUITMENT_SHEET_ALLOW_HTTP', false),
];
