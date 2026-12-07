<?php

declare(strict_types=1);

namespace App\Domain\Graph;

/**
 * The GraphQueryPort-to-document conversion three of the narrative
 * endpoints' logic already did, lifted out of the controller-only
 * BuildsGraphRagNarrative trait so a non-controller class
 * (GraphRagContextBuilder) can call it too.
 *
 * EXTRACTED, NOT REWRITTEN. Each method here is byte-for-byte the body
 * BuildsGraphRagNarrative previously held — none of the twelve existing
 * narrative controllers or their tests change behaviour, because the trait
 * now delegates to this class instead of computing the same thing itself.
 *
 * @see \App\Http\Controllers\Concerns\BuildsGraphRagNarrative
 */
final class GraphRagDocuments
{
    /**
     * GraphQueryPort::reasoningTrail()'s ordered `trail` turned into one
     * document per step, each carrying the relationship (and its edge
     * note, where one exists) that reached it from the previous step.
     *
     * @param  array<string,mixed>  $trail  GraphQueryPort::reasoningTrail()'s return
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    public static function fromReasoningTrail(array $trail): array
    {
        $nodesByKey = [];

        foreach ($trail['nodes'] ?? [] as $node) {
            $nodesByKey[$node['key']] = $node;
        }

        $edgesByPair = [];

        foreach ($trail['edges'] ?? [] as $edge) {
            $edgesByPair[$edge['from'].'|'.$edge['to']] = $edge;
            $edgesByPair[$edge['to'].'|'.$edge['from']] = $edge;
        }

        $documents = [];
        $previousKey = null;

        foreach ($trail['trail'] ?? [] as $step) {
            $key = GraphBuilder::key((string) $step['label'], (string) $step['id']);
            $node = $nodesByKey[$key] ?? null;

            if ($node === null) {
                $previousKey = $key;

                continue;
            }

            $lines = [sprintf('Step %d: %s "%s"', $step['step'], $node['label'], $node['title'] ?? $node['id'])];

            if (! empty($node['subtitle'])) {
                $lines[] = (string) $node['subtitle'];
            }

            foreach ((array) ($node['properties'] ?? []) as $propKey => $propValue) {
                if ($propValue === null || $propValue === '') {
                    continue;
                }

                $lines[] = sprintf('%s=%s', $propKey, is_scalar($propValue) ? (string) $propValue : (string) json_encode($propValue));
            }

            if ($previousKey !== null) {
                $edge = $edgesByPair[$previousKey.'|'.$key] ?? null;

                if ($edge !== null) {
                    $lines[] = sprintf('Reached via "%s" (%s)', $edge['label'], $edge['provenance']);

                    if (! empty($edge['note'])) {
                        $lines[] = 'Reasoning: '.$edge['note'];
                    }
                }
            }

            $documents[] = [
                'id'      => (string) $node['id'],
                'type'    => (string) $node['label'],
                'content' => implode('; ', $lines),
                'score'   => 1.0,
            ];

            $previousKey = $key;
        }

        return $documents;
    }

    /**
     * GraphQueryPort::detail()'s own facts and connections, plus one
     * document per neighbour GraphQueryPort::expand() returned.
     *
     * @param  array{node:array,facts:array,connections:array}  $detail  GraphQueryPort::detail()'s return
     * @param  array<string,mixed>  $expansion  GraphQueryPort::expand()'s return
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    public static function fromEntityContext(string $label, string $id, array $detail, array $expansion): array
    {
        $lines = [sprintf('%s "%s"', $label, $detail['node']['title'] ?? $id)];

        foreach ($detail['facts'] ?? [] as $fact) {
            $lines[] = sprintf('%s: %s', $fact['label'], $fact['value']);
        }

        foreach ($detail['connections'] ?? [] as $connection) {
            $lines[] = sprintf('%d %s (%s — %s)', $connection['count'], $connection['label'], $connection['relationship'], $connection['provenance']);
        }

        $documents = [[
            'id'      => $id,
            'type'    => $label,
            'content' => implode('; ', $lines),
            'score'   => 1.0,
        ]];

        $selfKey = GraphBuilder::key($label, $id);

        foreach ($expansion['nodes'] ?? [] as $node) {
            if ($node['key'] === $selfKey) {
                continue;
            }

            $edge = null;

            foreach ($expansion['edges'] ?? [] as $candidate) {
                if ($candidate['from'] === $node['key'] || $candidate['to'] === $node['key']) {
                    $edge = $candidate;

                    break;
                }
            }

            $neighbourLines = [sprintf('%s "%s"', $node['label'], $node['title'] ?? $node['id'])];

            if (! empty($node['subtitle'])) {
                $neighbourLines[] = (string) $node['subtitle'];
            }

            if ($edge !== null) {
                $neighbourLines[] = sprintf('Connected via "%s" (%s)', $edge['label'], $edge['provenance']);

                if (! empty($edge['note'])) {
                    $neighbourLines[] = 'Note: '.$edge['note'];
                }
            }

            $documents[] = [
                'id'      => (string) $node['id'],
                'type'    => (string) $node['label'],
                'content' => implode('; ', $neighbourLines),
                'score'   => 0.8,
            ];
        }

        return $documents;
    }

    /**
     * GraphQueryPort::summary()'s metric strip plus overview()'s own
     * branch nodes.
     *
     * @param  array<string,int|string|null>  $summary  GraphQueryPort::summary()'s return
     * @param  array<string,mixed>  $overview  GraphQueryPort::overview()'s return
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    public static function fromOrganizationBriefing(array $summary, array $overview): array
    {
        $summaryLine = implode('; ', array_map(
            static fn ($key, $value): string => sprintf('%s=%s', $key, is_scalar($value) ? (string) $value : (string) json_encode($value)),
            array_keys($summary),
            $summary,
        ));

        $documents = [[
            'id'      => 'organization-summary',
            'type'    => 'OrganizationSummary',
            'content' => 'Organization metrics: '.$summaryLine,
            'score'   => 1.0,
        ]];

        foreach ($overview['nodes'] ?? [] as $node) {
            if (($node['label'] ?? null) === 'Organization') {
                continue;
            }

            $lines = [sprintf('%s "%s"', $node['label'], $node['title'] ?? $node['id'])];

            if (! empty($node['subtitle'])) {
                $lines[] = (string) $node['subtitle'];
            }

            if (($node['count'] ?? null) !== null) {
                $lines[] = 'count='.$node['count'];
            }

            $documents[] = [
                'id'      => (string) ($node['id'] ?? $node['key']),
                'type'    => (string) ($node['label'] ?? 'Node'),
                'content' => implode('; ', $lines),
                'score'   => 0.7,
            ];
        }

        foreach ($overview['truncated'] ?? [] as $truncation) {
            $documents[] = [
                'id'      => 'truncated-'.$truncation['kind'],
                'type'    => 'Truncated',
                'content' => $truncation['reason'],
                'score'   => 0.5,
            ];
        }

        return $documents;
    }

    /**
     * Phase 1 KG/CG — ContextGraphService::build()'s four layers, shaped
     * into the same document contract. Each layer is already a direct read
     * (see that class), so this is formatting, not derivation.
     *
     * @param  array<string, mixed>  $contextGraph  ContextGraphService::build()'s return
     * @return array<int, array{id:string,type:string,content:string,score:float}>
     */
    public static function fromContextGraph(array $contextGraph): array
    {
        $documents = [];
        $layers = $contextGraph['layers'] ?? [];
        $subjectType = (string) ($contextGraph['subjectType'] ?? 'Entity');
        $subjectId = (string) ($contextGraph['subjectId'] ?? '');

        $identity = $layers['identity'] ?? null;

        if ($identity !== null) {
            $lines = [sprintf('%s "%s"', $subjectType, $identity['node']['title'] ?? $subjectId)];

            foreach ($identity['facts'] ?? [] as $fact) {
                $lines[] = sprintf('%s: %s', $fact['label'], $fact['value']);
            }

            $documents[] = [
                'id'      => $subjectId,
                'type'    => $subjectType,
                'content' => implode('; ', $lines),
                'score'   => 1.0,
            ];
        }

        foreach ($layers['activity'] ?? [] as $item) {
            $documents[] = [
                'id'      => (string) ($item['id'] ?? ''),
                'type'    => (string) ($item['label'] ?? 'Activity'),
                'content' => (string) ($item['summary'] ?? ''),
                'score'   => 0.8,
            ];
        }

        foreach ($layers['relationships']['nodes'] ?? [] as $node) {
            $content = sprintf('%s "%s"', $node['label'], $node['title'] ?? $node['id']);

            if (! empty($node['subtitle'])) {
                $content .= '; '.$node['subtitle'];
            }

            $documents[] = [
                'id'      => (string) $node['id'],
                'type'    => (string) $node['label'],
                'content' => $content,
                'score'   => 0.7,
            ];
        }

        foreach ($layers['history'] ?? [] as $item) {
            $documents[] = [
                'id'      => (string) ($item['id'] ?? ''),
                'type'    => (string) ($item['type'] ?? 'Outcome'),
                'content' => (string) ($item['summary'] ?? ''),
                'score'   => 0.6,
            ];
        }

        return $documents;
    }
}
