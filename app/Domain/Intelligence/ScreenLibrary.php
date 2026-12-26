<?php

namespace App\Domain\Intelligence;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The overview shown on the KASBA, Knowledge Library, Memory and ESO screens.
 *
 * Those screens each read one table of their own, which most organizations have
 * not filled yet, while the same subject is already recorded elsewhere (skills,
 * ratings, policies, procedures, decisions, job-role tasks). This gathers that.
 *
 * Read-only. Every number is counted from the organization's rows; a figure of
 * zero and a section with nothing in it are left out, never filled in.
 */
class ScreenLibrary
{
    public const SCREENS = ['kasba', 'knowledge', 'memory', 'eso'];

    /** An average over fewer people than this says too much about each of them. */
    private const MIN_PEOPLE = 5;

    private const LIMIT = 60;

    private const DIMENSIONS = [
        'knowledge' => ['Knowledge', 'What a person needs to know.'],
        'ability' => ['Ability', 'What a person is able to do.'],
        'skill' => ['Skill', 'What a person can do well through practice.'],
        'behaviour' => ['Behaviour', 'How a person acts while working.'],
        'attitude' => ['Attitude', 'The outlook a person brings to the work.'],
    ];

    public function forScreen(string $tenant, string $screen): array
    {
        $data = match ($screen) {
            'kasba' => $this->kasba($tenant),
            'knowledge' => $this->knowledge($tenant),
            'memory' => $this->memory($tenant),
            default => $this->eso($tenant),
        };

        $data['stats'] = array_values(array_filter($data['stats'], fn (array $s) => $s['value'] > 0));
        $data['sections'] = array_values(array_filter($data['sections'], fn (array $s) => $s['items'] !== []));

        return ['screen' => $screen] + $data;
    }

    private function kasba(string $tenant): array
    {
        $skills = $this->rows('s_users_skills', 'sub_institute_id', $tenant, ['id', 'title', 'description', 'category', 'department']);
        $links = $this->rows('s_user_skill_jobrole', 'sub_institute_id', $tenant, ['jobrole', 'skill', 'proficiency_level'], 5000);
        $items = $this->rows('competency_kasba_item', 'sub_institute_id', $tenant, ['id', 'kasba_type', 'item_label'], 2000);

        $ratings = [];
        $byType = [];
        if ($this->has('competency_kasba_rating')) {
            $base = fn () => DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->whereNotNull('rating');
            $ratings = $base()->selectRaw('kasba_item_id, avg(rating) a, count(distinct user_id) p')->groupBy('kasba_item_id')->get();
            $byType = $this->has('competency_kasba_item') ? DB::table('competency_kasba_rating as r')
                ->join('competency_kasba_item as i', 'i.id', '=', 'r.kasba_item_id')
                ->where('r.sub_institute_id', $tenant)->whereNotNull('r.rating')
                ->selectRaw('i.kasba_type, avg(r.rating) a, count(distinct r.user_id) p, count(*) c')
                ->groupBy('i.kasba_type')->get() : [];
        }

        $dimensions = [];
        foreach ($byType as $row) {
            if ($row->p < self::MIN_PEOPLE) {
                continue;
            }
            $key = strtolower((string) $row->kasba_type);
            [$label, $meaning] = self::DIMENSIONS[$key] ?? [ucfirst($key), ''];
            $dimensions[] = $this->item($key, $label, $meaning, [], [
                $this->fact('People rated', (int) $row->p),
                $this->fact('Ratings', (int) $row->c),
            ], [], round((float) $row->a, 1), 5);
        }

        $labels = $items->keyBy('id');
        $rated = collect($ratings)->filter(fn ($r) => $r->p >= self::MIN_PEOPLE && $labels->has($r->kasba_item_id))->sortBy('a')->values();
        $toItem = function ($r) use ($labels) {
            $item = $labels[$r->kasba_item_id];

            return $this->item((string) $item->id, $this->text($item->item_label, 160), '', [ucfirst((string) $item->kasba_type)],
                [$this->fact('People rated', (int) $r->p)], [], round((float) $r->a, 1), 5);
        };
        $half = intdiv($rated->count(), 2);
        $weak = $rated->take(min(8, max(1, $half)));
        $strong = $rated->reverse()->take(min(8, $half));

        $roles = $links->groupBy('jobrole')->sortByDesc->count()->take(self::LIMIT)->map(fn ($set, $role) => $this->item(
            (string) $role,
            (string) $role,
            '',
            [],
            [$this->fact('Skills needed', $set->count())],
            $set->take(15)->map(fn ($l) => trim($l->skill.($l->proficiency_level ? ' — level '.$l->proficiency_level : '')))->values()->all(),
        ))->values()->all();

        $skillItems = $skills->take(self::LIMIT * 3)->map(fn ($s) => $this->item(
            (string) $s->id,
            (string) $s->title,
            $this->text($s->description),
            array_values(array_filter([$s->category, $s->department])),
        ))->values()->all();

        $capabilities = $this->capabilities($tenant);
        $departments = $this->liveDepartments($tenant);

        return [
            'headline' => 'What people need to know, do and be — and where they stand today.',
            'stats' => [
                $this->stat('Skills recorded', $skills->count()),
                $this->stat('Job roles mapped', $links->pluck('jobrole')->unique()->count()),
                $this->stat('Items people are rated on', $items->count()),
                $this->stat('Ratings given', (int) collect($byType)->sum('c')),
                $this->stat('Capabilities', count($capabilities)),
                // Shown only when nothing above has been recorded yet.
                $this->stat('Departments', $skills->isEmpty() && $capabilities === [] ? count($departments) : 0),
            ],
            'sections' => [
                $this->section('dimensions', 'Where people stand', 'Average rating out of 5 for each KASBA dimension.', $dimensions),
                $this->section('improve', 'Improve these first', 'Lowest rated items. Plan training here.', $weak->map($toItem)->values()->all()),
                $this->section('strong', 'Already strong', 'Highest rated items. Use these people as mentors.', $strong->map($toItem)->values()->all()),
                $this->section('roles', 'What each job role needs', 'Skills expected for a role, with the level.', $roles),
                $this->section('skills', 'Skill library', 'Every skill recorded for your organization.', $skillItems, $skills->count()),
                $this->section('capabilities', 'Capabilities', 'Capabilities recorded in HP Brain.', $capabilities),
                $this->departmentsSection($departments),
                $this->guide(),
            ],
        ];
    }

    /** Capabilities recorded inside HP Brain, with the latest assessed level of each. */
    private function capabilities(string $tenant): array
    {
        $capabilities = $this->rows('hpbrain_capabilities', 'tenant_id', $tenant, ['id', 'name'], self::LIMIT);
        if ($capabilities->isEmpty() || ! $this->has('hpbrain_capability_proficiency') || ! $this->has('hpbrain_capability_assignments')) {
            return $capabilities->map(fn ($c) => $this->item((string) $c->id, (string) $c->name, ''))->all();
        }

        $levels = DB::table('hpbrain_capability_proficiency as p')
            ->join('hpbrain_capability_assignments as a', 'a.id', '=', 'p.assignment_id')
            ->where('p.tenant_id', $tenant)->where('a.tenant_id', $tenant)
            ->orderBy('p.created_date')
            ->get(['a.capability_id', 'p.assignment_id', 'p.knowledge_level', 'p.ability_level', 'p.skill_level', 'p.behaviour_level', 'p.attitude_level', 'p.state_source'])
            ->keyBy('assignment_id')
            ->groupBy('capability_id');

        return $capabilities->map(function ($c) use ($levels) {
            $set = $levels->get($c->id, collect());
            $values = [];
            $lines = [];
            foreach (array_keys(self::DIMENSIONS) as $dimension) {
                $average = $set->avg($dimension.'_level');
                if ($average !== null) {
                    $values[] = $average;
                    $lines[] = self::DIMENSIONS[$dimension][0].': '.round($average, 1).' / 5';
                }
            }
            $sample = $set->contains(fn ($row) => $row->state_source === 'demo-seeder');

            return $this->item((string) $c->id, (string) $c->name, '', $sample ? ['Sample record'] : [],
                $set->isEmpty() ? [] : [$this->fact('Assessments', $set->count())], $lines,
                $values === [] ? null : round(array_sum($values) / count($values), 1), $values === [] ? null : 5);
        })->all();
    }

    private function knowledge(string $tenant): array
    {
        $departments = $this->rows('hrms_departments', 'sub_institute_id', $tenant, ['id', 'department'], 2000, false)
            ->pluck('department', 'id');

        $documents = function (string $table, string $kind) use ($tenant, $departments) {
            return $this->rows($table, 'sub_institute_id', $tenant, ['id', 'department_id', 'title', 'code', 'description', 'category', 'status', 'version', 'review_date'], 300)
                ->map(fn ($d) => $this->item(
                    $kind.'-'.$d->id,
                    (string) $d->title,
                    $this->text($d->description),
                    array_values(array_filter([$departments[$d->department_id] ?? null, $d->category])),
                    array_values(array_filter([
                        $d->code ? $this->fact('Code', $d->code) : null,
                        $d->status ? $this->fact('Status', $d->status) : null,
                        $d->version ? $this->fact('Version', $d->version) : null,
                        $d->review_date ? $this->fact('Review by', substr((string) $d->review_date, 0, 10)) : null,
                    ])),
                ))->values()->all();
        };

        $policies = array_merge(
            $documents('department_policies', 'policy'),
            $this->rows('hpbrain_policies', 'tenant_id', $tenant, ['*'], 100)->map(fn ($p) => $this->item(
                'brain-'.$p->id,
                (string) ($p->name ?? $p->title ?? 'Policy'),
                $this->text($p->description ?? ''),
            ))->all(),
        );
        $sops = $documents('department_sops', 'sop');
        $ai = $this->rows('hpbrain_ai_policies', 'tenant_id', $tenant, ['id', 'name', 'description', 'status'], 100)
            ->map(fn ($p) => $this->item((string) $p->id, (string) $p->name, $this->text($p->description, 600), [], [$this->fact('Status', (string) $p->status)]))->all();
        $lessons = $this->lessons($tenant);
        $assets = $this->rows('hpbrain_knowledge_assets', 'tenant_id', $tenant, ['id', 'title', 'category', 'content'], 100)
            ->map(fn ($a) => $this->item((string) $a->id, (string) $a->title, $this->text($a->content, 600), array_values(array_filter([$a->category]))))->all();

        return [
            'headline' => 'Every rule, procedure and lesson your organization has on record, in one place.',
            'stats' => [
                $this->stat('Policies', count($policies)),
                $this->stat('Procedures (SOP)', count($sops)),
                $this->stat('AI use rules', count($ai)),
                $this->stat('Lessons learned', count($lessons)),
            ],
            'sections' => [
                $this->section('assets', 'Saved articles', 'Added by your team.', $assets),
                $this->section('policies', 'Policies', 'The rules people follow.', $policies),
                $this->section('sops', 'Procedures (SOP)', 'How the work is done, step by step.', $sops),
                $this->section('lessons', 'Lessons learned', 'What past work has taught.', $lessons),
                $this->section('ai', 'AI use rules', 'How AI may be used in each area.', $ai),
                $this->departmentsSection($this->liveDepartments($tenant)),
            ],
        ];
    }

    private function memory(string $tenant): array
    {
        $lessons = $this->lessons($tenant);

        $decisions = $this->rows('hpbrain_decisions', 'tenant_id', $tenant, ['id', 'rationale', 'status', 'decided_by', 'created_date'], 200)
            ->sortByDesc('created_date')->values()
            ->map(function ($d) {
                $sample = $d->decided_by === 'demo-seeder' || str_starts_with((string) $d->rationale, '[demo]');

                return $this->item((string) $d->id, $this->text(str_replace('[demo] ', '', (string) $d->rationale), 160) ?: 'Decision', '',
                    $sample ? ['Sample record'] : [],
                    [$this->fact('Status', (string) $d->status), $this->fact('Date', substr((string) $d->created_date, 0, 10))]);
            })->all();

        $names = $this->rows('hpbrain_eso_definitions', 'tenant_id', $tenant, ['id', 'name'], 500)->pluck('name', 'id');
        $runs = $this->rows('hpbrain_eso_executions', 'tenant_id', $tenant, ['id', 'eso_id', 'eso_definition_id', 'status', 'created_date'], 100)
            ->map(fn ($r) => $this->item((string) $r->id, (string) ($names[$r->eso_definition_id] ?? $names[$r->eso_id] ?? 'Action run'), '', [],
                [$this->fact('Status', (string) $r->status), $this->fact('Started', substr((string) $r->created_date, 0, 10))]))->all();

        $watched = [];
        $signals = 0;
        if ($this->has('hpbrain_signals')) {
            $groups = DB::table('hpbrain_signals')->where('tenant_id', $tenant)
                ->selectRaw('classification, count(*) c, max(created_date) d')->groupBy('classification')->orderByDesc('c')->limit(20)->get();
            foreach ($groups as $g) {
                $signals += (int) $g->c;
                $watched[] = $this->item('signal-'.$g->classification, ucfirst(str_replace(['_', '-'], ' ', (string) $g->classification)) ?: 'Unclassified', '', [],
                    [$this->fact('Times seen', (int) $g->c), $this->fact('Last seen', substr((string) $g->d, 0, 10))]);
            }
        }

        return [
            'headline' => 'What your organization noticed, decided, did and learned.',
            'stats' => [
                $this->stat('Things noticed', $signals),
                $this->stat('Decisions recorded', count($decisions)),
                $this->stat('Actions run', count($runs)),
                $this->stat('Lessons learned', count($lessons)),
            ],
            'sections' => [
                $this->section('lessons', 'Lessons learned', 'Read these before repeating similar work.', $lessons),
                $this->section('decisions', 'Decisions taken', 'Latest first.', $decisions),
                $this->section('runs', 'Actions run', 'Work that was carried out.', $runs),
                $this->section('watched', 'What keeps happening', 'Signals grouped by type, most frequent first.', $watched),
                $this->departmentsSection($this->liveDepartments($tenant)),
            ],
        ];
    }

    private function eso(string $tenant): array
    {
        $runs = [];
        foreach ($this->rows('hpbrain_eso_executions', 'tenant_id', $tenant, ['eso_id', 'eso_definition_id'], 5000) as $run) {
            $key = $run->eso_definition_id ?: $run->eso_id;
            $runs[$key] = ($runs[$key] ?? 0) + 1;
        }

        $ready = $this->rows('hpbrain_eso_definitions', 'tenant_id', $tenant, ['id', 'name', 'status', 'version', 'trigger_description', 'objective', 'procedure_steps', 'trust_level'], 200)
            ->map(fn ($e) => $this->item((string) $e->id, (string) $e->name, $this->text($e->trigger_description ?: $e->objective), [],
                array_values(array_filter([
                    $this->fact('Status', (string) $e->status),
                    $this->fact('Version', (string) $e->version),
                    isset($runs[$e->id]) ? $this->fact('Times run', $runs[$e->id]) : null,
                ])),
                $this->steps($e->procedure_steps)))->all();

        $departments = $this->rows('hrms_departments', 'sub_institute_id', $tenant, ['id', 'department'], 2000, false)->pluck('department', 'id');
        $sops = $this->rows('department_sops', 'sub_institute_id', $tenant, ['id', 'department_id', 'title', 'code', 'description'], 300)
            ->map(fn ($s) => $this->item((string) $s->id, (string) $s->title, $this->text($s->description),
                array_values(array_filter([$departments[$s->department_id] ?? null])),
                $s->code ? [$this->fact('Code', $s->code)] : []))->all();

        $tasks = $this->rows('s_user_jobrole_task', 'sub_institute_id', $tenant, ['jobrole', 'critical_work_function', 'task'], 8000);
        $byRole = $tasks->groupBy('jobrole')->sortByDesc->count()->take(self::LIMIT)->map(fn ($set, $role) => $this->item(
            (string) $role,
            (string) $role,
            '',
            [],
            [$this->fact('Tasks', $set->count())],
            $set->take(12)->map(fn ($t) => $this->text($t->task, 200))->values()->all(),
        ))->values()->all();

        return [
            'headline' => 'Ready ways of doing work — what can be run now, and what can be turned into one next.',
            'stats' => [
                $this->stat('Ready to run', count($ready)),
                $this->stat('Times run', array_sum($runs)),
                $this->stat('Written procedures', count($sops)),
                $this->stat('Everyday tasks', $tasks->count()),
            ],
            'sections' => [
                $this->section('ready', 'Ready actions (ESO)', 'Open one to see its steps.', $ready),
                $this->section('sops', 'Procedures you already follow', 'Good first candidates to turn into an ESO.', $sops),
                $this->section('tasks', 'Everyday work by job role', 'Repeated tasks worth standardising.', $byRole),
                $this->departmentsSection($this->liveDepartments($tenant)),
                $this->section('how', 'What makes a good ESO', 'Use this checklist when you write one.', [
                    $this->item('trigger', '1. When to use it', 'The situation that should start this action.'),
                    $this->item('steps', '2. Steps', 'What to do, in order, so two people do it the same way.'),
                    $this->item('owner', '3. Who does it', 'The role responsible, and whom to tell if it fails.'),
                    $this->item('proof', '4. How you know it worked', 'The record or number to check afterwards.'),
                ]),
            ],
        ];
    }

    private function liveDepartments(string $tenant): array
    {
        return $this->rows('hrms_departments', 'sub_institute_id', $tenant, ['id', 'department'])->pluck('department', 'id')->all();
    }

    private function lessons(string $tenant): array
    {
        return $this->rows('hpbrain_learnings', 'tenant_id', $tenant, ['id', 'pattern', 'description', 'domain', 'confidence', 'created_date'], 100)
            ->map(fn ($l) => $this->item((string) $l->id, $this->text($l->pattern, 200), $this->text($l->description, 600),
                array_values(array_filter([$l->domain])), [$this->fact('Date', substr((string) $l->created_date, 0, 10))]))->all();
    }

    private function guide(): array
    {
        $items = [];
        foreach (self::DIMENSIONS as $key => [$label, $meaning]) {
            $items[] = $this->item('guide-'.$key, $label, $meaning);
        }

        return $this->section('guide', 'What KASBA means', 'The five things every capability is made of.', $items);
    }

    /** The one thing every organization has: somewhere to start collecting from. */
    private function departmentsSection(array $departments): array
    {
        $items = [];
        foreach (array_slice($departments, 0, self::LIMIT, true) as $id => $name) {
            $items[] = $this->item('dept-'.$id, (string) $name, 'Ask this team for its procedures and lessons.');
        }

        return $this->section('departments', 'Departments to collect from', 'Where this organization’s working knowledge sits.', $items);
    }

    private function has(string $table): bool
    {
        return Schema::hasTable($table);
    }

    private function rows(string $table, string $tenantColumn, string $tenant, array $columns, int $limit = 500, bool $liveOnly = true)
    {
        if (! $this->has($table)) {
            return collect();
        }
        $query = DB::table($table)->where($tenantColumn, $tenant);
        if ($liveOnly && Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->limit($limit)->get($columns);
    }

    private function steps(?string $json): array
    {
        $steps = json_decode((string) $json, true);
        if (! is_array($steps)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($s) => $this->text(is_string($s) ? $s : ($s['action'] ?? $s['description'] ?? $s['step'] ?? $s['title'] ?? ''), 300),
            array_values($steps),
        )));
    }

    private function text(mixed $value, int $max = 320): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)) ?? '');

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)).'…' : $text;
    }

    private function stat(string $label, int $value): array
    {
        return ['label' => $label, 'value' => $value];
    }

    private function fact(string $label, mixed $value): array
    {
        return ['label' => $label, 'value' => (string) $value];
    }

    private function item(string $id, string $title, string $text, array $tags = [], array $facts = [], array $lines = [], ?float $score = null, ?int $max = null): array
    {
        return compact('id', 'title', 'text', 'tags', 'facts', 'lines', 'score', 'max');
    }

    private function section(string $key, string $title, string $help, array $items, ?int $total = null): array
    {
        return ['key' => $key, 'title' => $title, 'help' => $help, 'total' => $total ?? count($items), 'items' => $items];
    }
}
