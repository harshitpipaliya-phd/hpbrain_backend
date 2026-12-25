<?php

namespace App\Domain\Intelligence;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plain-language cards about what needs attention in one organization.
 *
 * READ ONLY, computed on request. Every number comes from the organization's own
 * rows. A cause is stated as recorded only when a person or process recorded one
 * (a hypothesis on a case); otherwise it is worded as something to check.
 */
final class StoryBuilder
{
    private const LIMIT = 12;
    private const DONE = ['resolved', 'dismissed', 'closed'];
    private const RANK = ['high' => 0, 'medium' => 1, 'low' => 2];

    /** @return list<array<string, mixed>> */
    public function forOrganization(string $tenantId): array
    {
        $stories = array_merge($this->signals($tenantId), $this->tasks($tenantId), $this->cases($tenantId));
        // The organization's own findings come before sample rows, then by urgency.
        usort($stories, fn (array $a, array $b) => [$a['sample'], self::RANK[$a['level']]] <=> [$b['sample'], self::RANK[$b['level']]]);

        return array_slice($stories, 0, self::LIMIT);
    }

    /** @return list<array<string, mixed>> */
    private function signals(string $tenantId): array
    {
        $rows = DB::table('hpbrain_signals')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('rule_key')->where('rule_key', '<>', '')
            ->whereNotIn('status', self::DONE)
            ->orderByDesc('updated_date')->limit(200)
            ->get(['id', 'rule_key', 'severity', 'status', 'metadata']);

        $out = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) $row->metadata, true) ?: [];
            $story = self::fromSignal((string) $row->rule_key, $meta);
            if ($story === null) {
                continue;
            }
            // Newest first, so the first of each subject is the current one.
            $out[$story['title']] ??= $story + [
                'id' => (string) $row->id,
                'level' => self::level((string) $row->severity),
                'status' => (string) $row->status,
                'sample' => ! empty($meta['demo']),
            ];
        }

        return array_values($out);
    }

    /**
     * Words for one detected condition, or null when its numbers are missing.
     *
     * @param array<string, mixed> $m
     * @return array<string, mixed>|null
     */
    public static function fromSignal(string $rule, array $m): ?array
    {
        $n = static fn (string $k): ?float => isset($m[$k]) && is_numeric($m[$k]) ? (float) $m[$k] : null;
        $f = static fn (?float $v): string => number_format((float) $v);
        $pct = static fn (float $v): string => number_format($v * 100) . '%';
        $when = ! empty($m['period']) ? ' in ' . $m['period'] : '';
        $card = static fn (string $title, string $story, string $check, string $action, array $facts, string $view) => [
            'title' => $title, 'story' => $story, 'reason' => $check, 'reasonRecorded' => false,
            'action' => $action, 'facts' => $facts, 'view' => $view,
        ];
        $fact = static fn (string $label, string $value) => ['label' => $label, 'value' => $value];

        switch ($rule) {
            case 'complaint_sla_breach':
                if ($n('breachShare') === null) return null;
                return $card('Complaints are being solved too slowly',
                    "{$f($n('breachedCount'))} of {$f($n('totalCount'))} complaints{$when} took longer than {$f($n('thresholdHours'))} hours.",
                    'Are some zones or complaint types much slower than the rest?',
                    'Open the slowest complaints and find the step where they wait.',
                    [$fact('Late', $pct($n('breachShare'))), $fact('Late complaints', $f($n('breachedCount')))], 'signals');
            case 'complaint_zone_concentration':
                if ($n('zoneShare') === null || empty($m['zone'])) return null;
                return $card("{$m['zone']} has the most complaints",
                    "{$f($n('zoneCount'))} of {$f($n('totalCount'))} complaints{$when} came from {$m['zone']}.",
                    "Is there a network or equipment problem in {$m['zone']}, or are there simply more customers there?",
                    "Compare {$m['zone']} with other zones per customer, then inspect the area.",
                    [$fact('Share', $pct($n('zoneShare'))), $fact('Complaints', $f($n('zoneCount')))], 'signals');
            case 'complaint_repeat_subscribers':
                if ($n('affectedCount') === null) return null;
                return $card('The same customers keep complaining',
                    "{$f($n('affectedCount'))} customers complained {$f($n('threshold'))} or more times{$when}. The highest was {$f($n('worstCaseCount'))} times.",
                    'Are their problems closed without being fixed?',
                    'Call these customers first and check their connection end to end.',
                    [$fact('Customers', $f($n('affectedCount'))), $fact('Most by one', $f($n('worstCaseCount')))], 'signals');
            case 'complaint_root_cause_unrecorded':
                if ($n('blankShare') === null) return null;
                return $card('Nobody writes why a complaint happened',
                    "{$f($n('blankCount'))} of {$f($n('closedCount'))} closed complaints{$when} have no reason written.",
                    'Is the reason field optional or missing from the closing step?',
                    'Make a reason required before a complaint can be closed.',
                    [$fact('Without reason', $pct($n('blankShare'))), $fact('Complaints', $f($n('blankCount')))], 'signals');
            case 'helpdesk_call_drop_rate':
                if ($n('dropRate') === null) return null;
                return $card('Many helpdesk calls are dropped',
                    "{$f($n('droppedCalls'))} of {$f($n('offeredCalls'))} calls{$when} were not answered through, with {$f($n('agentCount'))} agents.",
                    'Are there too few agents at busy hours?',
                    'Check calls hour by hour and move agents to the busiest times.',
                    [$fact('Dropped', $pct($n('dropRate'))), $fact('Agents', $f($n('agentCount')))], 'signals');
            case 'work_order_cancellation_rate':
                if ($n('cancellationShare') === null) return null;
                return $card('Work orders are being cancelled',
                    "{$f($n('cancelledCount'))} of {$f($n('totalCount'))} work orders were cancelled.",
                    'Are they cancelled by customers, or raised twice by mistake?',
                    'Record a cancel reason and review the most common one.',
                    [$fact('Cancelled', $pct($n('cancellationShare'))), $fact('Orders', $f($n('cancelledCount')))], 'signals');
            case 'work_order_stalled':
                if ($n('stalledCount') === null) return null;
                return $card('Work orders are stuck',
                    "{$f($n('stalledCount'))} work orders have not moved for more than {$f($n('thresholdDays'))} days.",
                    'Are they waiting for material, a visit or an approval?',
                    'Give each stuck order an owner and a date.',
                    [$fact('Stuck', $f($n('stalledCount'))), $fact('All orders', $f($n('totalCount')))], 'signals');
            case 'people_without_department':
                if (! $n('affectedCount')) return null;
                return $card('Some people have no department',
                    "{$f($n('affectedCount'))} people are not placed in any department, so their work is missing from department results.",
                    'Were they added without choosing a department?',
                    'Open People and assign a department to each.',
                    [$fact('People', $f($n('affectedCount')))], 'people');
            case 'departments_without_manager':
                if (! $n('affectedCount')) return null;
                return $card('Departments have no manager',
                    "{$f($n('affectedCount'))} departments have no one named as responsible.",
                    'Is there a leader who was never entered in the system?',
                    'Name one manager for each of these departments.',
                    [$fact('Departments', $f($n('affectedCount')))], 'departments');
        }

        // Detectors that already wrote their own words.
        if (empty($m['title']) || empty($m['description'])) {
            return null;
        }
        $facts = [];
        if (! empty($m['department'])) $facts[] = $fact('Department', (string) $m['department']);
        if (! empty($m['observedRecords'])) $facts[] = $fact('Records', $f($n('observedRecords')));
        if (! empty($m['observedPeople'])) $facts[] = $fact('People', $f($n('observedPeople')));

        return $card((string) $m['title'], (string) $m['description'], '',
            (string) ($m['recommendedAction'] ?? ''), $facts, 'signals');
    }

    /** @return list<array<string, mixed>> */
    private function tasks(string $tenantId): array
    {
        if (! Schema::hasTable('task')) {
            return [];
        }
        $by = DB::table('task')->where('sub_institute_id', $tenantId)
            ->selectRaw('UPPER(status) as s, COUNT(*) as n')->groupBy(DB::raw('UPPER(status)'))->pluck('n', 's');
        $total = (int) $by->sum();
        $pending = (int) ($by['PENDING'] ?? 0);
        if ($total === 0 || $pending / $total < 0.5) {
            return [];
        }

        return [[
            'id' => 'tasks-pending',
            'title' => $pending === $total ? 'No task is marked as finished' : 'Most tasks are still pending',
            'level' => 'high',
            'status' => 'open',
            'sample' => false,
            'story' => number_format($pending) . ' of ' . number_format($total) . ' tasks still show as pending.',
            'reason' => 'Is the work not being done, or is nobody updating the task status?',
            'reasonRecorded' => false,
            'action' => 'Ask each team to update task status weekly, then review what is truly late.',
            'facts' => [
                ['label' => 'Pending', 'value' => round($pending / $total * 100) . '%'],
                ['label' => 'Tasks', 'value' => number_format($total)],
            ],
            'view' => 'departments',
        ]];
    }

    /** Investigations that carry a written description. @return list<array<string, mixed>> */
    private function cases(string $tenantId): array
    {
        $cases = DB::table('hpbrain_cases')->where('tenant_id', $tenantId)
            ->where('description', 'not like', 'Opened automatically%')
            ->orderByDesc('updated_date')->limit(self::LIMIT)
            ->get(['id', 'title', 'description', 'status', 'created_by']);
        if ($cases->isEmpty()) {
            return [];
        }
        $reasons = DB::table('hpbrain_hypotheses')->where('tenant_id', $tenantId)
            ->whereIn('case_id', $cases->pluck('id'))->orderByDesc('confidence')
            ->get(['case_id', 'statement', 'confidence', 'status'])->groupBy('case_id');

        return $cases->filter(fn ($c) => trim((string) $c->description) !== '')->map(function ($c) use ($reasons) {
            [$story, $why] = array_pad(explode('Why it matters:', (string) $c->description, 2), 2, '');
            $best = $reasons->get($c->id)?->first();
            $facts = [];
            if ($best) {
                $facts[] = ['label' => 'Confidence', 'value' => round((float) $best->confidence * 100) . '%'];
            }

            return [
                'id' => (string) $c->id,
                'title' => (string) $c->title,
                'level' => in_array($c->status, self::DONE, true) ? 'low' : 'medium',
                'status' => (string) $c->status,
                'sample' => str_contains((string) $c->created_by, 'demo'),
                'story' => trim($story . ($why !== '' ? ' ' . trim($why) : '')),
                'reason' => $best ? (string) $best->statement : '',
                'reasonRecorded' => (bool) $best,
                'action' => '',
                'facts' => $facts,
                'view' => 'deliberation',
            ];
        })->values()->all();
    }

    private static function level(string $severity): string
    {
        return match (strtolower($severity)) {
            'critical', 'high' => 'high',
            'medium' => 'medium',
            default => 'low',
        };
    }
}
