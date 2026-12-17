<?php

return [
    /*
    | When true, attendance and ZKTeco API routes are exposed without JWT auth.
    | The cross-domain integration endpoints (including the mobile-day mirror)
    | are deliberately outside the auth guards, as they always have been.
    */
    'api_public' => env('INTEGRATION_API_PUBLIC', true),

    /*
    | Shared secret sent as a bearer on outbound machine-to-machine calls (the
    | mobile day mirror). Receivers keep the integration endpoints outside their
    | guards by convention, so this is an identity hint, not an access rule. It
    | falls back to ERP_API_TOKEN, the secret this deployment already uses for
    | hrm.
    */
    'service_token' => (string) (env('INTEGRATION_SERVICE_TOKEN') ?: env('ERP_API_TOKEN', '')),

    /*
    | HRM (hrm) is the single mobile attendance sink. Mobile punches are
    | mirrored there, and days it already holds are mirrored back here.
    */
    'hrm_base_url' => rtrim((string) env('INTEGRATION_HRM_BASE_URL', 'https://hrm.ciphercall.dev'), '/'),
];
