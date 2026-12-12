<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

/**
 * The execution document code writes for one approved shot before a model fills it in, beside the plan draft
 * (Moto3DShotDraft). FIXED by code: the identity of the shot, the pins of the model, the source and the libraries, and
 * one binding for each (step, actor) of the approved action timeline — one per person the step names, one of the
 * vehicle for a step no person does — with the step id, the actor, the events and the milliseconds of the step and
 * `continues` when the same event and actor run on in the next shot of the approved timeline (the progress the next
 * binding takes over at is the share of the time of that event and actor already played). FILL, for the model: the
 * behavior of each binding, its phase, objects, parameters and evidence, the resources (props) and the interaction
 * points it uses (only from the points the design gives, Moto3DInteractionPoints), and assumptions. Segments, writes
 * and every generated list are left to the compiler. Candidate behaviors per binding are ranked by the fits of the
 * library against the work of the shot: data to help, never the choice. Nothing of the prose of a step is read for
 * numbers or motion; it is handed on as the source the choice is made from.
 */
final class Moto3DExecutionDraft
{
    public const DRAFT_VERSION = 'moto-3d-execution-draft-v1';

    /** @var list<string> what the model fills in each binding */
    public const BINDING_FILL = ['behavior_id', 'behavior_version', 'phase', 'objects', 'parameters', 'evidence'];

    /** @var list<string> what the compiler writes and the model leaves empty */
    public const COMPILED = ['bindings.segments', 'bindings.writes', 'deformations', 'surface_events', 'hand_actions', 'mechanisms', 'constraints', 'expected_results'];

    /**
     * @param  array<string, mixed>  $shot  the stored shot of the approved shot plan
     * @param  array<string, mixed>  $planDraft  what Moto3DShotDraft::build() gave for the shot (document, fixed, fill, context)
     * @param  array{id: string, sha256: string, manifest: array<string, mixed>}  $model  the 3D model in use
     * @param  array<string, mixed>  $sources  design (parts, connections), timeline (the shots of the approved shot plan in their order), source_fingerprint, location (the approved location of the shot)
     * @return array{document: array<string, mixed>, fixed: array{values: array<string, mixed>, items: list<array{list: string, key: string, value: array<string, mixed>, fields: list<string>}>}, fill: list<string>, compiled: list<string>, coverage: list<array<string, mixed>>, points: list<array<string, mixed>>, gaps: list<string>}
     */
    public static function build(array $shot, array $planDraft, array $model, array $sources): array
    {
        $shot = Moto3DFilmShotAdapter::shot($shot, $model);

        $plan = (array) $planDraft['document'];
        $shotId = (string) $shot['id'];
        $gaps = [];
        $fingerprint = $sources['source_fingerprint'] ?? null;

        if (! is_string($fingerprint) || $fingerprint === '') {
            $gaps[] = "Nguồn của shot {$shotId} chưa đủ để có source fingerprint — execution chưa ghim được nguồn.";
        }

        $design = is_array($sources['design'] ?? null) ? $sources['design'] : (is_array($sources['resources'] ?? null) ? $sources['resources'] : null);
        $points = $design === null ? [] : Moto3DInteractionPoints::fromDesign($design, (array) $model['manifest']);
        $gaps = [...$gaps, ...($design === null ? ['Không có thiết kế đã duyệt — không có điểm tương tác của xe.'] : Moto3DInteractionPoints::gaps($design, (array) $model['manifest']))];
        $bindings = [];
        $coverage = [];
        $kinds = self::partKinds($design);

        foreach (array_values(array_filter((array) ($shot['action_timeline'] ?? []), 'is_array')) as $index => $step) {
            foreach (Moto3DFilmShotAdapter::stepActors($step) as $actor) {
                $binding = [
                    'binding_id' => $step['id'].'.'.$actor,
                    'step_id' => (string) $step['id'],
                    'actor' => $actor,
                    'event_ids' => array_values(array_map('strval', (array) ($step['event_ids'] ?? []))),
                    'behavior_id' => null,
                    'behavior_version' => null,
                    'start_ms' => (int) $step['start_ms'],
                    'end_ms' => (int) $step['end_ms'],
                    'phase' => null,
                    'objects' => (object) [],
                    'parameters' => (object) [],
                    'segments' => [],
                    'writes' => [],
                    'evidence' => [],
                    'continues' => self::continues($shot, $step, $actor, (array) ($sources['timeline'] ?? $sources['timeline_index'] ?? [])),
                ];
                $bindings[] = $binding;
                $coverage[] = [
                    'shot_id' => $shotId,
                    'binding_id' => $binding['binding_id'],
                    'step_id' => $binding['step_id'],
                    'actor' => $actor,
                    'event_ids' => $binding['event_ids'],
                    'start_ms' => $binding['start_ms'],
                    'end_ms' => $binding['end_ms'],
                    'source' => "/action_timeline/{$index}",
                    'action' => $step['action'] ?? null,
                    'result' => $step['result'] ?? null,
                    'continues' => $binding['continues'],
                    'candidates' => self::candidates($actor, (array) ($shot['work_items'] ?? []), $kinds, $binding['end_ms'] - $binding['start_ms']),
                ];
            }
        }

        $document = [
            'format' => Moto3DExecutionCheck::FORMAT,
            'schema_version' => Moto3DExecutionCheck::SCHEMA_VERSION,
            'project_id' => (string) $plan['project_id'],
            'shot_id' => $shotId,
            'pins' => [
                'plan_id' => null,
                'plan_sha256' => null,
                'model_id' => (string) $model['id'],
                'model_sha256' => 'sha256:'.preg_replace('/^sha256:/', '', (string) $model['sha256']),
                'source_fingerprint' => (string) ($fingerprint ?? ''),
                'behaviors' => Moto3DBehaviorCatalog::pin(is_array($shot['film_set'] ?? null) ? Moto3DBehaviorCatalog::filmSha256() : null),
                'props' => Moto3DPropCatalog::pin(is_array($shot['film_set'] ?? null) ? Moto3DPropCatalog::filmSha256() : null),
                'tolerances' => Moto3DTolerances::pin(is_array($shot['film_set'] ?? null) ? Moto3DTolerances::filmSha256() : null),
                'compiler' => Moto3DBehaviorCompiler::VERSION,
                'checker' => Moto3DExecutionCheck::VERSION,
            ],
            'bindings' => $bindings,
            'resources' => [],
            'interaction_points' => [],
            'deformations' => [],
            'surface_events' => [],
            'hand_actions' => [],
            'mechanisms' => [],
            'constraints' => [],
            'expected_results' => [],
            'assumptions' => [],
        ];
        $fixed = ['values' => [], 'items' => []];

        foreach (['format', 'schema_version', 'project_id', 'shot_id'] as $key) {
            $fixed['values']['/'.$key] = $document[$key];
        }

        foreach (['model_id', 'model_sha256', 'source_fingerprint', 'behaviors', 'props', 'tolerances', 'compiler', 'checker'] as $key) {
            $fixed['values']['/pins/'.$key] = $document['pins'][$key];
        }

        foreach ($bindings as $binding) {
            $fixed['items'][] = ['list' => '/bindings', 'key' => 'binding_id', 'value' => $binding, 'fields' => ['binding_id', 'step_id', 'actor', 'event_ids', 'start_ms', 'end_ms', 'continues']];
        }

        $fill = [
            ...array_map(static fn (string $field): string => 'bindings.'.$field, self::BINDING_FILL),
            'bindings.phase (unique for each event across the film)',
            'resources (props of the prop catalogue the sources name, each with evidence; assumption when the sources give no shape)',
            'interaction_points (only from points)',
            'assumptions',
        ];

        return ['document' => $document, 'fixed' => $fixed, 'fill' => $fill, 'compiled' => self::COMPILED, 'coverage' => $coverage, 'points' => $points, 'gaps' => array_values(array_unique($gaps))];
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the film handoff, adapted
     * @param  array<string, mixed>  $action  the source action of a step
     * @param  list<array<string, mixed>>  $timeline  the timeline index of the handoff: each shot with the ids of its actions in their order
     * @return ?array{shot_id: string, binding_id: string, progress_from: float} the binding of the next shot of the timeline that plays the same source action on (the step at the place of the action in that shot, the same actor), with the share of the action clock played up to it; null when the action completes in this shot or the next shot does not hold it
     */
    private static function actionContinues(array $shot, array $action, string $actor, array $timeline): ?array
    {
        if (($action['completes'] ?? true) === true || $actor === 'vehicle') {
            return null;
        }

        $ids = array_map(static fn (mixed $row): string => is_array($row) ? (string) ($row['id'] ?? '') : '', $timeline);
        $at = array_search((string) $shot['id'], $ids, true);
        $next = $at === false ? null : ($timeline[$at + 1] ?? null);
        $place = is_array($next) ? array_search((string) $action['action_id'], array_map('strval', (array) ($next['action_ids'] ?? [])), true) : false;

        if ($place === false) {
            return null;
        }

        return ['shot_id' => (string) $next['id'], 'binding_id' => sprintf('STEP%02d', $place + 1).'.'.$actor, 'progress_from' => round((int) $action['progress_end_ms'] / max(1, (int) $action['duration_ms']), 6)];
    }

    /**
     * @param  array<string, mixed>  $shot
     * @param  array<string, mixed>  $step
     * @param  list<array<string, mixed>>  $timeline  the shots of the approved shot plan in their order
     * @return ?array{shot_id: string, binding_id: string, progress_from: float} the binding of the next shot that carries the same event and actor on, with the share of the time of that event and actor played up to it; null when there is none
     */
    private static function continues(array $shot, array $step, string $actor, array $timeline): ?array
    {
        if (is_array($step['source_action'] ?? null)) {
            return self::actionContinues($shot, $step['source_action'], $actor, $timeline);
        }

        $events = array_values(array_map('strval', (array) ($step['event_ids'] ?? [])));

        if ($events === [] || $actor === 'vehicle') {
            return null;
        }

        $ids = array_map(static fn (mixed $row): string => is_array($row) ? (string) ($row['id'] ?? '') : '', $timeline);
        $at = array_search((string) $shot['id'], $ids, true);

        if ($at === false || ! is_array($timeline[$at + 1] ?? null)) {
            return null;
        }

        $played = static function (array $row) use ($events, $actor): array {
            $steps = [];

            foreach ((array) ($row['action_timeline'] ?? []) as $item) {
                if (is_array($item) && array_intersect($events, (array) ($item['event_ids'] ?? [])) !== [] && in_array($actor, (array) ($item['actor_ids'] ?? []), true)) {
                    $steps[] = $item;
                }
            }

            return $steps;
        };
        $next = $played($timeline[$at + 1]);

        if ($next === []) {
            return null;
        }

        $before = 0;
        $total = 0;

        for ($i = 0; $i <= $at + 1; $i++) {
            foreach (is_array($timeline[$i]) ? $played($timeline[$i]) : [] as $item) {
                $length = (int) $item['end_ms'] - (int) $item['start_ms'];
                $total += $length;

                if ($i < $at || ($i === $at && (int) $item['start_ms'] <= (int) $step['start_ms'])) {
                    $before += $length;
                }
            }
        }

        for ($i = $at + 2; $i < count($timeline); $i++) {
            $more = is_array($timeline[$i]) ? $played($timeline[$i]) : [];

            if ($more === []) {
                break;
            }

            foreach ($more as $item) {
                $total += (int) $item['end_ms'] - (int) $item['start_ms'];
            }
        }

        return ['shot_id' => (string) $timeline[$at + 1]['id'], 'binding_id' => $next[0]['id'].'.'.$actor, 'progress_from' => $total > 0 ? round($before / $total, 6) : 0.0];
    }

    /**
     * @param  list<mixed>  $workItems  the work of the shot
     * @param  array<string, string>  $kinds  the kind of each part of the design
     * @return list<array{behavior_id: string, version: int, score: int, fits: list<string>, fits_duration: bool}> every behavior the actor can play, ranked by how many fits of the library the work of the shot meets, then by the order of the library; fits_duration tells whether the step is inside its duration range
     */
    private static function candidates(string $actor, array $workItems, array $kinds, int $length): array
    {
        $rows = [];
        $kind = $actor === 'vehicle' ? 'vehicle' : 'person';
        $values = ['operations' => [], 'part_kinds' => [], 'start_status' => [], 'end_status' => []];

        foreach ($workItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $values['operations'][] = (string) ($item['operation'] ?? '');

            foreach ((array) ($item['parts'] ?? []) as $part) {
                $values['part_kinds'][] = $kinds[(string) ($part['part'] ?? '')] ?? '';
                $values['start_status'][] = (string) ($part['start_status'] ?? '');
                $values['end_status'][] = (string) ($part['end_status'] ?? '');
            }
        }

        foreach (Moto3DBehaviorCatalog::ids() as $order => $id) {
            $behavior = Moto3DBehaviorCatalog::behavior($id);

            if (! in_array($kind, (array) $behavior['actor_kinds'], true)) {
                continue;
            }

            $met = [];

            foreach ($values as $dimension => $given) {
                $wanted = $behavior['fits'][$dimension] ?? null;

                if (is_array($wanted) && array_intersect($wanted, $given) !== []) {
                    $met[] = $dimension;
                }
            }

            $rows[] = ['behavior_id' => $id, 'version' => (int) $behavior['version'], 'score' => count($met), 'fits' => $met, 'fits_duration' => $length >= $behavior['duration_ms']['min'] && $length <= $behavior['duration_ms']['max'], 'order' => $order];
        }

        usort($rows, static fn (array $a, array $b): int => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);

        return array_map(static fn (array $row): array => array_diff_key($row, ['order' => true]), $rows);
    }

    /** @return array<string, string> the kind of each part of the design by id */
    private static function partKinds(?array $design): array
    {
        $kinds = [];

        foreach ((array) ($design['parts'] ?? []) as $part) {
            if (is_array($part) && is_string($part['id'] ?? null)) {
                $kinds[$part['id']] = (string) ($part['kind'] ?? '');
            }
        }

        return $kinds;
    }
}
