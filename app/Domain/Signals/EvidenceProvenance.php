<?php

namespace App\Domain\Signals;

use Carbon\Carbon;

/**
 * Honest provenance for auto-generated evidence.
 *
 * `ts` is when the source row was observed (taken from the row when it carries
 * a timestamp), `ingestedAt` is when this system wrote it, and `confidence`
 * reflects how complete the source row was rather than a constant 1.0.
 */
final class EvidenceProvenance
{
    /** Content keys that may carry the source row's own timestamp. */
    private const TIME_KEYS = [
        'observedAt', 'occurredAt', 'updatedAt', 'updated_at', 'modifiedAt',
        'lastActivityAt', 'createdAt', 'created_at', 'recordedAt',
    ];

    /** Keys describing the finding, not the source row; excluded from completeness. */
    private const META_KEYS = ['source', 'issue', 'recordId'];

    /** @param array<string, mixed> $content */
    public static function observedAt(array $content): ?string
    {
        foreach (self::TIME_KEYS as $key) {
            $value = $content[$key] ?? null;

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            try {
                return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /** Share of the source row's fields that actually carry a value (0.05..1.0). */
    public static function completeness(array $content): float
    {
        $total = 0;
        $filled = 0;

        foreach ($content as $key => $value) {
            if (in_array($key, self::META_KEYS, true)) {
                continue;
            }

            $total++;

            if ($value !== null && $value !== '' && $value !== []) {
                $filled++;
            }
        }

        if ($total === 0) {
            return 0.5; // only an id survived: say so, do not claim certainty
        }

        return round(max(0.05, $filled / $total), 2);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array{provenance: array<string, mixed>, confidence: float}
     */
    public static function build(array $content, string $source): array
    {
        $ingestedAt = now()->format('Y-m-d\TH:i:s\Z');
        $observedAt = self::observedAt($content);
        $confidence = self::completeness($content);

        return [
            'provenance' => [
                'source'     => $source,
                'ts'         => $observedAt ?? $ingestedAt,
                'observedAt' => $observedAt,
                'ingestedAt' => $ingestedAt,
                'confidence' => $confidence,
            ],
            'confidence' => $confidence,
        ];
    }
}
