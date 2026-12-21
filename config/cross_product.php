<?php

declare(strict_types=1);

/**
 * Unified KG Phase 1 — credentials EB accepts from K-12 and G2G calling in
 * (today: the Enrichment Engine's quarantine review API, routes/api.php).
 *
 * Deliberately not part of config/brain.php, which is EB's own product
 * constants (confidence weights, KASBA dimensions) — this is the inbound
 * half of a cross-product contract, not a Brain domain setting.
 */
return [
    /**
     * Every secret a caller's service JWT may validly be signed with, tried
     * in order (CROSS_PRODUCT_JWT_SECRETS, comma-separated) — a list, not a
     * single value, so a secret can be rotated by adding the new one here
     * before removing the old, the same overlap-window reason
     * BrainAuthenticate (next_lms_erp) accepts multiple secrets.
     *
     * @var array<int, string>
     */
    'service_jwt_secrets' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CROSS_PRODUCT_JWT_SECRETS', ''))
    ))),

    /** Which products' tokens AuthenticateCrossProductCaller will accept. */
    'allowed_callers' => ['K-12', 'G2G'],
];
