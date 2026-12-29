<?php

namespace App\Services\Graph;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Turns a hpbrain_kg_graph_outbox health check's finding into an actual
 * email instead of just a log line — added 2026-12-28 after
 * `LaravelScheduler_hpbrain_backend` sat Disabled for ~67 hours with nothing
 * noticing. Mirrors `App\Services\Graph\GraphSyncAlertNotifier` in the
 * sibling K12 (`next_lms_erp`) and G2G (`hp_erp`) codebases; kept as a
 * separate copy rather than a shared package since the three apps don't
 * share a deploy unit.
 *
 * Cooldown-based so a sustained outage pages once, then at most hourly, not
 * every check interval; a matching `resolved()` call fires once on recovery.
 * If sending itself fails, that failure is logged but never thrown — a
 * broken alert path must never break the health check calling it.
 */
class GraphSyncAlertNotifier
{
    private const COOLDOWN_MINUTES = 60;

    private const UNHEALTHY_FLAG_TTL_DAYS = 7;

    public function unhealthy(string $product, string $summary, array $context = []): void
    {
        $cooldownKey = $this->cooldownKey($product);

        if (Cache::has($cooldownKey)) {
            return;
        }

        $sent = $this->send(
            subject: "[{$product}] Knowledge Graph sync is unhealthy",
            summary: $summary,
            context: $context,
        );

        if ($sent) {
            Cache::put($cooldownKey, true, now()->addMinutes(self::COOLDOWN_MINUTES));
            Cache::put($this->unhealthyFlagKey($product), true, now()->addDays(self::UNHEALTHY_FLAG_TTL_DAYS));
        }
    }

    public function resolved(string $product, string $summary, array $context = []): void
    {
        $flagKey = $this->unhealthyFlagKey($product);

        if (! Cache::pull($flagKey)) {
            return;
        }

        $this->send(
            subject: "[{$product}] Knowledge Graph sync has recovered",
            summary: $summary,
            context: $context,
        );
    }

    private function send(string $subject, string $summary, array $context): bool
    {
        $to = config('alerts.ops_recipient');

        if (! $to) {
            Log::warning('Graph sync alert suppressed: OPS_ALERT_EMAIL is not configured', [
                'subject' => $subject,
            ]);

            return false;
        }

        $body = $this->formatBody($summary, $context);

        try {
            Mail::raw($body, function ($message) use ($to, $subject) {
                $message->to($to)->subject($subject);
            });

            return true;
        } catch (Throwable $e) {
            Log::error('Failed to send graph sync alert email', [
                'subject' => $subject,
                'error'   => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function formatBody(string $summary, array $context): string
    {
        $lines = [$summary, ''];

        foreach ($context as $key => $value) {
            $lines[] = $key . ': ' . (is_scalar($value) || $value === null ? $value : json_encode($value));
        }

        $lines[] = '';
        $lines[] = 'Checked at ' . now()->toDateTimeString();

        return implode("\n", $lines);
    }

    private function cooldownKey(string $product): string
    {
        return "graph-sync-alert:{$product}:cooldown";
    }

    private function unhealthyFlagKey(string $product): string
    {
        return "graph-sync-alert:{$product}:was-unhealthy";
    }
}
