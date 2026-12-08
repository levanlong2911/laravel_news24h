<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Services\Video\Video3DTaskSupport;
use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/** Manual studio interactions use the same behavior compiler and checks as approved AI shots. */
final class Moto3DStudioInteractions
{
    /** Model anchors are authored in vehicle coordinates. Canonical point IDs keep core contact resolution intact. */
    public static function modelPoints(array $model): array
    {
        $points = [];
        foreach ($model['parts'] ?? [] as $part) {
            if (($part['present'] ?? false) !== true) {
                continue;
            }
            foreach ($part['anchors'] ?? [] as $anchor) {
                $kind = match ($anchor['id']) {
                    'left_grip', 'right_grip' => 'grip', 'left_peg', 'right_peg' => 'foot_rest',
                    default => Moto3DInteractionPoints::ANCHOR_KINDS[$anchor['kind'] ?? ''] ?? 'contact',
                };
                $points[] = ['id' => 'point:'.$part['part_id'].'_'.$anchor['id'], 'frame' => 'vehicle', 'position' => $anchor['position'],
                    'normal' => $anchor['normal'] ?? null, 'kind' => $kind,
                    'evidence' => [['source' => 'shot', 'pointer' => '/model/parts/'.$part['part_id'].'/anchors/'.$anchor['id'], 'value' => 'Authored model anchor']]];
            }
        }

        return $points;
    }

    /**
     * Interactions are structured rows: actor, behavior_id, start_ms, end_ms, objects and parameters.
     * Resources and interaction_points use the existing execution contract, never executable code.
     * The camera and environment of the studio plan remain the user's choices.
     *
     * @return array{plan: array, execution: array, problems: array}
     */
    public static function compile(array $plan, array $scene, array $model, ?string $behaviorHash = null, array $studio = []): array
    {
        $behaviorHash ??= Moto3DBehaviorCatalog::studioHash();
        $anchors = array_column(self::modelPoints($model), null, 'id');
        foreach ($scene['interaction_points'] ?? [] as $point) {
            if (preg_match('/^point:P[0-9]{2,3}_[a-z][a-z0-9_]*$/', $point['id'] ?? '') !== 1) {
                continue;
            }
            $anchor = $anchors[$point['id']] ?? null;
            if ($anchor === null || ($point['frame'] ?? null) !== 'vehicle' || ! is_array($point['position'] ?? null) || count($point['position']) !== 3
                || array_filter([0, 1, 2], static fn (int $axis): bool => ! is_numeric($point['position'][$axis]) || abs($point['position'][$axis] - $anchor['position'][$axis]) > 0.000001) !== []) {
                throw new RuntimeException('Điểm '.$point['id'].' khác điểm gốc của mô hình — lấy lại điểm từ mô hình trước khi biên dịch.');
            }
        }
        foreach ($plan['actions'] as $core) {
            foreach ($scene['interactions'] ?? [] as $interaction) {
                if (($interaction['actor'] ?? null) === $core['actor'] && ($interaction['start_ms'] ?? PHP_INT_MAX) < $core['end_ms'] && ($interaction['end_ms'] ?? 0) > $core['start_ms']) {
                    throw new RuntimeException('Hai hành động của '.$core['actor'].' bị trùng thời gian.');
                }
            }
        }
        [$plan, $rows, $corePoints] = self::normalizeCoreActions($plan, $scene);
        $stationary = [];
        $rootPlacements = [];
        $steps = [];
        $bindings = [];
        $busy = [];
        foreach ($plan['actions'] as $action) {
            $busy[$action['actor']][] = [$action['start_ms'], $action['end_ms']];
        }
        foreach ($rows as $index => $row) {
            $behavior = Moto3DBehaviorCatalog::behavior((string) ($row['behavior_id'] ?? ''), $behaviorHash);
            if ($behavior === null) {
                throw new RuntimeException('Không có hành vi tương tác '.($row['behavior_id'] ?? '').'.');
            }
            $actor = $row['actor'] ?? '';
            $actors = array_column($plan['initial_state']['characters'], 'id');
            if (! in_array($actor, $actors, true)) {
                throw new RuntimeException('Tương tác chưa có nhân vật hợp lệ.');
            }
            $start = $row['start_ms'] ?? null;
            $end = $row['end_ms'] ?? null;
            if (! is_int($start) || ! is_int($end) || $start < 0 || $end <= $start || $end > $plan['output']['duration_ms']) {
                throw new RuntimeException('Thời gian tương tác phải nằm trong cảnh, tính bằng mili giây nguyên.');
            }
            foreach ($busy[$actor] ?? [] as [$from, $to]) {
                if ($start < $to && $end > $from) {
                    throw new RuntimeException('Hai hành động của '.$actor.' bị trùng thời gian.');
                }
            }
            $busy[$actor][] = [$start, $end];
            $parameters = (array) ($row['parameters'] ?? []);
            $errors = Moto3DExecutionCheck::parameterErrors($parameters, $behavior['parameters'], '/parameters');
            if ($errors !== []) {
                throw new RuntimeException('Tham số tương tác không hợp lệ: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
            }
            $stepId = 'STEP'.str_pad((string) (count($plan['actions']) + 1), 2, '0', STR_PAD_LEFT);
            $eventId = 'EV'.str_pad((string) (count($plan['actions']) + 1), 2, '0', STR_PAD_LEFT);
            $steps[] = ['id' => $stepId, 'actor_ids' => [$actor], 'event_ids' => [$eventId], 'start_ms' => $start, 'end_ms' => $end];
            $plan['actions'][] = ['id' => $stepId, 'event_ids' => [$eventId], 'actor' => $actor, 'kind' => 'stand', 'object' => null, 'start_ms' => $start, 'end_ms' => $end, 'contacts' => []];
            $bindings[] = [
                'binding_id' => $stepId.'.'.$actor, 'step_id' => $stepId, 'actor' => $actor, 'event_ids' => [$eventId],
                'behavior_id' => $behavior['id'], 'behavior_version' => $behavior['version'], 'start_ms' => $start, 'end_ms' => $end,
                'phase' => 'studio_interaction', 'objects' => (object) ($row['objects'] ?? []), 'parameters' => (object) $parameters,
                'segments' => [], 'writes' => [], 'continues' => null,
                'evidence' => [['source' => 'shot', 'pointer' => $row['_source_pointer'] ?? '/interactions/'.$index, 'value' => 'User-authored studio action compiled as '.$behavior['id']]],
            ];
            if ($row['_stationary_observation'] ?? false) {
                $stationary[$stepId.'.'.$actor] = true;
            }
            if (isset($row['_hold_root'])) {
                $rootPlacements[$stepId.'.'.$actor] = $row['_hold_root'];
            }
        }

        // Studio scene IDs remain Snn in the editor; the engine receives its established shot identity.
        if (preg_match('/^S([0-9]+)$/', $plan['shot_id'], $match)) {
            $plan['shot_id'] = 'SC'.$match[1].'_SH01';
        }
        if (! preg_match('/^[a-f0-9-]{36}$/i', $plan['model_id'])) {
            $plan['model_id'] = self::uuid($plan['model_sha256']);
        }
        $execution = [
            'format' => Moto3DExecutionCheck::FORMAT, 'schema_version' => match ($studio['hands'] ?? null) {
                'neutral_fit_v2' => '1.7.0',
                'neutral_fit_v1' => '1.6.0',
                'neutral_key_strokes_v1' => '1.5.0',
                'neutral_grip_pocket_v2' => '1.4.0',
                'neutral_grip_pocket_v1' => '1.3.0',
                'palm_pocket' => '1.2.0',
                default => (Moto3DBehaviorCatalog::behavior('fasten', $behaviorHash)['version'] ?? 1) >= 2 ? '1.1.0' : Moto3DExecutionCheck::SCHEMA_VERSION,
            },
            'project_id' => $plan['project_id'], 'shot_id' => $plan['shot_id'],
            'pins' => ['plan_id' => null, 'plan_sha256' => null, 'model_id' => $plan['model_id'], 'model_sha256' => $plan['model_sha256'],
                'source_fingerprint' => CanonicalJson::hash($scene)] + Video3DTaskSupport::libraryPins(),
            'bindings' => $bindings, 'resources' => array_values($scene['resources'] ?? []),
            'interaction_points' => [...array_values($scene['interaction_points'] ?? []), ...$corePoints],
            'deformations' => [], 'surface_events' => [], 'hand_actions' => [], 'mechanisms' => [], 'constraints' => [], 'expected_results' => [], 'assumptions' => [],
        ];
        $execution['pins']['behaviors'] = Moto3DBehaviorCatalog::pin($behaviorHash);
        $execution = Video3DTaskSupport::storedExecution($execution);
        $schema = Moto3DStructure::schemaErrors($execution, Moto3DExecutionCheck::schemaFile($execution), Moto3DExecutionCheck::SCHEMA_ID);
        if ($schema !== []) {
            throw new RuntimeException('Dữ liệu tương tác không đúng cấu trúc: '.implode(' | ', $schema));
        }
        [$execution, $derivations] = self::resolvePlacements($plan, $execution, $model, $stationary, $rootPlacements);
        $result = Moto3DBehaviorCompiler::compile($plan, $execution, $model);
        $result['derivations'] = $derivations;
        $result['plan'] = Moto3DShotPlanner::finalState($result['plan'], $model);
        $result['execution'] = Video3DTaskSupport::storedExecution($result['execution']);
        $context = Video3DTaskSupport::executionContext($steps, $result['plan'], $model, ['draft' => true]);
        $checked = Moto3DExecutionCheck::check($result['execution'], $result['plan'], $model, $context);
        $result['problems'] = [...$result['problems'], ...$checked['problems']];
        if (array_filter($result['problems'], static fn (array $p): bool => ($p['severity'] ?? 'error') === 'error') === []) {
            $result['problems'] = [...$result['problems'], ...(new Moto3DRuntimeCheck)->check($result['plan'], $result['execution'], $model, $steps, [], ['studio' => $studio])];
        }
        $hash = Moto3DShotDraft::hash($result['plan']);
        $result['execution']['pins']['plan_sha256'] = $hash;
        $result['execution']['pins']['plan_id'] = self::uuid($hash);

        return $result;
    }

    /**
     * The existing ride-in compiler solves backwards from stop_at. Studio positions name the start of a scene instead.
     * Derive an omitted stop from that compiler's own displacement and the preceding executed position. Explicit stops
     * stay user-owned; incompatible stops are refused rather than teleporting the vehicle between steps.
     */
    private static function resolvePlacements(array $plan, array $execution, array $model, array $stationary, array $rootPlacements): array
    {
        $order = array_keys($execution['bindings']);
        usort($order, static fn (int $a, int $b): int => $execution['bindings'][$a]['start_ms'] <=> $execution['bindings'][$b]['start_ms']);
        $prefix = [];
        $derived = [];
        foreach ($order as $index) {
            $binding = $execution['bindings'][$index];
            if (isset($rootPlacements[$binding['binding_id']])) {
                [$position] = Moto3DBehaviorCompiler::executedActorRoot($plan, array_replace($execution, ['bindings' => $prefix]), $model, $binding['actor'], $binding['start_ms']);
                foreach ($execution['interaction_points'] as &$point) {
                    if ($point['id'] === $binding['objects']['destination']) {
                        $point['position'] = $position;
                    }
                }
                unset($point);
            }
            if (isset($stationary[$binding['binding_id']])) {
                $placement = Moto3DBehaviorCompiler::stationaryObservation($plan, array_replace($execution, ['bindings' => $prefix]), $model,
                    $binding['actor'], $binding['objects']['target'], $binding['start_ms']);
                $errors = Moto3DExecutionCheck::parameterErrors($placement, Moto3DBehaviorCatalog::behavior('observe')['parameters'], '/parameters');
                if ($errors !== []) {
                    throw new RuntimeException('Vị trí quan sát hiện tại ngoài phạm vi hành vi observe: '.json_encode($errors, JSON_UNESCAPED_UNICODE));
                }
                $execution['bindings'][$index]['parameters'] = array_replace($binding['parameters'], $placement);
                $binding = $execution['bindings'][$index];
            }
            if ($binding['behavior_id'] === 'ride_in_stop') {
                $trial = Moto3DBehaviorCompiler::compile($plan, array_replace($execution, ['bindings' => [$binding]]), $model);
                $trialTrack = self::vehiclePositionKeys($trial['plan']);
                if ($trialTrack !== []) {
                    $start = $plan['vehicle']['position'];
                    if ($prefix !== []) {
                        $before = Moto3DBehaviorCompiler::compile($plan, array_replace($execution, ['bindings' => $prefix]), $model);
                        foreach (self::vehiclePositionKeys($before['plan']) as $key) {
                            if ($key['t_ms'] <= $binding['start_ms']) {
                                $start = $key['value'];
                            }
                        }
                    }
                    $first = $trialTrack[0]['value'];
                    if (isset($binding['parameters']['stop_at'])) {
                        $gap = sqrt(array_sum(array_map(static fn (int $a): float => ($start[$a] - $first[$a]) ** 2, [0, 1, 2])));
                        if ($gap > 0.02) {
                            throw new RuntimeException('Điểm dừng của '.$binding['binding_id'].' làm xe nhảy vị trí '.round($gap, 3).' m ở đầu bước. Sửa điểm dừng, tốc độ hoặc thời lượng; bỏ điểm dừng để tính từ chuyển động trước đó.');
                        }
                    } else {
                        $last = $trialTrack[count($trialTrack) - 1]['value'];
                        $stop = array_map(static fn (int $a): float => round($start[$a] + $last[$a] - $first[$a], 6), [0, 1, 2]);
                        $execution['bindings'][$index]['parameters']['stop_at'] = $stop;
                        $derived[] = ['code' => 'studio.stop_position_derived', 'binding_id' => $binding['binding_id'],
                            'message' => 'Điểm dừng '.$binding['binding_id'].' được tính từ vị trí xe trước bước, tốc độ và thời lượng: ['.implode(', ', $stop).'] m.'];
                    }
                }
            }
            $prefix[] = $execution['bindings'][$index];
        }

        return [$execution, $derived];
    }

    /** Walk/observe from the simple editor become library bindings when the scene has execution. No second root writer. */
    private static function normalizeCoreActions(array $plan, array $scene): array
    {
        $rows = array_map(static fn (array $row, int $index): array => $row + ['_source_pointer' => '/interactions/'.$index], array_values($scene['interactions'] ?? []), array_keys(array_values($scene['interactions'] ?? [])));
        $points = [];
        $actors = [];
        foreach ($plan['actions'] as $index => $action) {
            $sourceIndex = $index;
            $original = $action;
            foreach ($scene['actions'] ?? [] as $sourceKey => $source) {
                if ($source['actor'] === $action['actor'] && $source['start_ms'] === $action['start_ms'] && $source['end_ms'] === $action['end_ms']) {
                    $sourceIndex = $sourceKey;
                    $original = $source;
                }
            }
            $row = ['actor' => $action['actor'], 'start_ms' => $action['start_ms'], 'end_ms' => $action['end_ms'], 'parameters' => [], '_source_pointer' => '/actions/'.$sourceIndex];
            if ($action['kind'] === 'walk') {
                $goal = null;
                foreach ($plan['tracks'] as $track) {
                    if ($track['target'] !== 'character:'.$action['actor'] || $track['property'] !== 'position') {
                        continue;
                    }
                    foreach ($track['keys'] as $key) {
                        if ($key['t_ms'] === $action['end_ms']) {
                            $goal = $key['value'];
                        }
                    }
                }
                if ($goal === null) {
                    throw new RuntimeException('Không đọc được điểm đến của hành động đi bộ '.$action['id'].'.');
                }
                $id = 'point:studio_walk_'.($index + 1);
                if (in_array($id, array_column($scene['interaction_points'] ?? [], 'id'), true)) {
                    throw new RuntimeException('Mã điểm '.$id.' dành cho đường đi được biên dịch.');
                }
                $points[] = ['id' => $id, 'frame' => 'world', 'position' => $goal, 'normal' => null, 'kind' => 'contact',
                    'evidence' => [['source' => 'shot', 'pointer' => '/actions/'.$sourceIndex, 'value' => 'Destination authored in the studio simple-action editor']]];
                $row += ['behavior_id' => 'walk_to', 'objects' => ['destination' => $id]];
                $row['parameters'] = ['stand_distance_m' => 0];
            } elseif (in_array($action['kind'], ['point', 'tap', 'crouch_inspect'], true) && $action['object'] !== null) {
                $row += ['behavior_id' => 'present_subject', 'objects' => ['target' => $action['object']], '_stationary_observation' => true];
                $row['parameters'] = ['gesture' => $action['kind'], 'hand' => $original['hand'] ?? 'hand_r'];
                if ($action['kind'] === 'tap') {
                    if (! is_string($original['contact_point'] ?? null)) {
                        throw new RuntimeException('Hành động chạm cần chọn điểm tiếp xúc cụ thể trong phần tương tác.');
                    }
                    $row['objects']['contact'] = $original['contact_point'];
                }
            } elseif ($action['kind'] === 'observe' && $action['object'] !== null) {
                $row += ['behavior_id' => 'observe', 'objects' => ['target' => $action['object']], '_stationary_observation' => true];
            } elseif (in_array($original['kind'], ['stand', 'turn'], true)) {
                $id = 'point:studio_hold_'.($index + 1);
                if (in_array($id, array_column($scene['interaction_points'] ?? [], 'id'), true)) {
                    throw new RuntimeException('Mã điểm '.$id.' dành cho vị trí đứng được biên dịch.');
                }
                $points[] = ['id' => $id, 'frame' => 'world', 'position' => [0, 0, 0], 'normal' => null, 'kind' => 'contact',
                    'evidence' => [['source' => 'shot', 'pointer' => '/actions/'.$sourceIndex, 'value' => 'Keep the executed root position at this authored action boundary']]];
                $row += ['behavior_id' => 'walk_to', 'objects' => ['destination' => $id], '_hold_root' => ['kind' => $original['kind']]];
                $row['parameters'] = ['stand_distance_m' => 0, 'face' => $original['kind'] === 'turn' ? 'target' : 'keep'];
                if ($original['kind'] === 'turn') {
                    $row['parameters']['stand_azimuth_deg'] = Moto3DCoordinates::normalizeDeg((float) ($original['heading_deg'] ?? 0) - 180);
                }
            } else {
                throw new RuntimeException('Chưa ghép được hành động thường "'.$action['kind'].'" với tương tác trong cùng cảnh. Hành động chưa được thực hiện; cần bộ chuyển tương ứng.');
            }
            $rows[] = $row;
            $actors['character:'.$action['actor']] = true;
        }
        if ($actors !== []) {
            $plan['tracks'] = array_values(array_filter($plan['tracks'], static fn (array $t): bool => ! isset($actors[$t['target']]) || ! in_array($t['property'], ['position', 'heading_deg'], true)));
        }
        $plan['actions'] = [];
        usort($rows, static fn (array $a, array $b): int => $a['start_ms'] <=> $b['start_ms']);

        return [$plan, $rows, $points];
    }

    private static function vehiclePositionKeys(array $plan): array
    {
        foreach ($plan['tracks'] as $track) {
            if ($track['target'] === 'vehicle' && $track['property'] === 'position') {
                return $track['keys'];
            }
        }

        return [];
    }

    private static function uuid(string $identity): string
    {
        $hex = hash('sha256', 'studio-model:'.$identity);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-8'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }
}
