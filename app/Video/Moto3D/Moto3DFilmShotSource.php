<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Superyacht\Support\CanonicalJson;

/**
 * The input of the 3D module for one shot of a film handoff (moto-3d-film-input-v2). The shot is carried once, with
 * its actions, states, appearance and environment inside it; beside it stand only what the shot does not hold: a
 * compact index of the timeline, the ledger of the actions it plays, the design records of the references it reaches
 * — every part and every connection of the dependency closure the handoff pinned as the appearance of the shot, so a
 * connection of a part in the shot is kept whether or not the part at its other end is shown —,
 * the execution bindings of the operations it uses, the real assets PHP resolved, the capabilities with every missing
 * requirement, and the pins. The whole plan, the whole design and the other shots are never copied in.
 * A shot of moto-shots-handoff-v2 gives moto-3d-film-input-v3: the same input at the frame rate of the film, with the
 * binding contract of its typed camera and the pins of its camera intent and of the camera catalog.
 */
final class Moto3DFilmShotSource
{
    public const VERSION = 'moto-3d-film-input-v2';

    /** @var string the input of a shot of moto-shots-handoff-v2: the shot with its typed camera, the binding contract of every reference the camera is bound to, and the pins of the camera intent and of the camera catalog (resources/ai/moto/schemas/Moto3DFilmInput-3.0.0.schema.json) */
    public const VERSION_CAMERA = 'moto-3d-film-input-v3';

    /** @var list<int> the frame rates a shot of moto-shots-handoff-v2 is laid out, evaluated and captured at; a shot of moto-shots-handoff-v1 keeps Moto3DShotDraft::FPS */
    public const CAMERA_FPS = [24, 30];

    /** @var string the two fingerprints of a 3D source: semantic of the plan and the text sources it pinned, asset of the images, the model and the bindings in use. A new image changes the asset fingerprint alone, so what was built from the old one lapses and the plan stays as it is */
    public const FINGERPRINTS = 'moto-3d-film-source-v2';

    /** @var list<string> the fields of a design part the 3D planner and the execution draft read beside the model: which part it is, of what kind, under which parent, and the interaction points the design names on it */
    private const PART_KEYS = ['id', 'kind', 'name', 'parent', 'present', 'points'];

    public static function profileProblem(array $plan): ?string
    {
        $film = (array) ($plan['film'] ?? []);
        $rates = ($plan['version'] ?? null) === \App\Video\Moto\MotoShotFilmPlanner::VERSION_CAMERA ? self::CAMERA_FPS : [Moto3DShotDraft::FPS];

        return in_array($film['fps'] ?? null, $rates, true) && ($film['aspect_ratio'] ?? null) === '9:16'
            ? null
            : 'Profile shot là '.($film['aspect_ratio'] ?? 'chưa rõ').', '.($film['fps'] ?? 'chưa rõ').' FPS; Three.js hiện hỗ trợ 1080×1920, '.implode(' hoặc ', $rates).' FPS — không đổi FPS, crop khung hoặc kéo thời lượng.';
    }

    /**
     * The binding contract of the camera of a shot of moto-shots-handoff-v2: for every reference its camera is bound to
     * — the target, the framing references, the frame of reference, the focus, what a segment looks at, the rig of a
     * point of view and the two ends of a rack focus — the source its geometry comes from, the node it is read from,
     * whether that is ready, and the hash of the source. A reference with no source is reported by its own name; nothing
     * stands in for it.
     *
     * @param  array<string, mixed>  $shot  a shot of the handoff with a typed camera
     * @param  list<array<string, mixed>>  $assets  the real resources PHP resolved for the shot
     * @param  list<array{code: string, ref: string, state: string, message: string}>  $requirements  the requirements of the shot: an object of the set whose geometry is ready stands in the floor plan the shot pinned
     * @return list<array{ref: string, kind: ?string, roles: list<string>, needs: list<string>, by: list<string>, source: string, node: ?string, state: string, sha256: ?string, message: string}>
     */
    public static function cameraBindings(array $shot, array $assets, array $requirements = []): array
    {
        $bySemantic = [];
        $built = array_column(array_filter($requirements, static fn (array $row): bool => $row['code'] === 'geometry_profile' && $row['state'] === 'ready'), 'message', 'ref');

        foreach ($assets as $asset) {
            $bySemantic[(string) $asset['kind']][(string) $asset['semantic_ref']] = $asset;
        }

        $place = $shot['environment']['place'] ?? null;
        $rows = [];

        foreach ((array) ($shot['camera']['bindings'] ?? []) as $binding) {
            $ref = (string) $binding['ref'];
            $kind = $binding['kind'] ?? null;
            $needs = implode(', ', (array) $binding['needs']);
            $model = $bySemantic['model']['vehicle'] ?? null;
            $node = $bySemantic['part_node'][$ref] ?? null;
            $row = match (true) {
                $kind === 'vehicle' => ['source' => 'model', 'node' => null, 'state' => $model === null ? 'missing' : 'ready', 'sha256' => $model['sha256'] ?? null, 'message' => $model === null ? "Camera gắn vào {$ref} ({$needs}) nhưng chưa có Mô hình Moto 3D dùng được." : "{$ref} đọc từ Mô hình Moto 3D đang dùng."],
                $kind === 'part' => ['source' => 'model_part', 'node' => $node['node'] ?? null, 'state' => $node === null ? 'missing' : 'ready', 'sha256' => $node['sha256'] ?? null, 'message' => $node === null ? "Camera gắn vào {$ref} ({$needs}) nhưng part này không có node trong Mô hình Moto 3D đang dùng." : "{$ref} đọc từ node {$node['node']} của Mô hình Moto 3D."],
                $kind === 'character' => ['source' => 'character_rig', 'node' => in_array('rig_transform', (array) $binding['needs'], true) ? 'head' : 'chest', 'state' => 'ready', 'sha256' => null, 'message' => in_array('rig_transform', (array) $binding['needs'], true) ? "{$ref}: điểm nhìn lấy từ khung đầu của người nộm, không lấy gốc dưới chân." : "{$ref} đọc từ người nộm của shot."],
                $kind === 'location' => ['source' => 'environment', 'node' => substr($ref, 9), 'state' => is_array($place) ? 'ready' : 'missing', 'sha256' => is_array($place) ? CanonicalJson::hash($place) : null, 'message' => is_array($place) ? "{$ref} là hệ trục của bối cảnh dựng từ địa điểm của shot." : "Camera đo trong {$ref} nhưng shot không có dữ liệu địa điểm để dựng hệ trục."],
                isset($built[$ref]) => ['source' => 'environment', 'node' => substr($ref, (int) strpos($ref, '/') + 1), 'state' => 'ready', 'sha256' => $shot['environment']['uses'][0]['environment']['manifest_sha256'] ?? null, 'message' => $built[$ref]],
                in_array($kind, ['prop', 'object'], true) => ['source' => 'none', 'node' => null, 'state' => 'missing', 'sha256' => null, 'message' => "Camera gắn vào {$ref} ({$needs}) nhưng {$ref} chưa có profile hoặc converter hình học — không thay bằng part, tâm xe hay tâm địa điểm."],
                default => ['source' => 'none', 'node' => null, 'state' => 'missing', 'sha256' => null, 'message' => "Camera gắn vào {$ref} ({$needs}) nhưng chưa có điểm, vùng hình học hoặc binding tọa độ — không thay bằng tâm xe hay tâm địa điểm."],
            };
            $rows[] = ['ref' => $ref, 'kind' => $kind, 'roles' => array_values((array) $binding['roles']), 'needs' => array_values((array) $binding['needs']), 'by' => array_values((array) $binding['by'])] + $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $plan  the handoff
     * @param  list<array<string, mixed>>  $assets  the real resources PHP resolved for the shot, each with its semantic reference, ids, hash, pin and role
     * @param  ?list<array{code: string, ref: string, required_for: string, state: string, message: string}>  $requirements  what the shot needs to be laid out and to be performed in full, each ready, missing, unsupported or stale; null reads requirements() of the plan alone
     * @param  array<string, string>  $fingerprints  semantic_fingerprint and asset_fingerprint of the source, kept with the pins
     * @return array{version: string, shot_id: string, source_fingerprint: string, film: mixed, frame_policy: mixed, shot: array<string, mixed>, timeline_index: list<array<string, mixed>>, action_ledger: list<array<string, mixed>>, resources: array{parts: list<array<string, mixed>>, connections: list<array<string, mixed>>}, execution_bindings: array{catalog_version: mixed, actions: list<array<string, mixed>>, operations: list<array<string, mixed>>}, assets: list<array<string, mixed>>, capabilities: array{level: string, requirements: list<array<string, mixed>>}, pins: array<string, mixed>}
     */
    public static function inputs(array $shot, array $plan, string $fingerprint, array $assets = [], ?array $requirements = null, array $fingerprints = []): array
    {
        $requirements ??= self::requirements($shot, $plan);
        $ids = array_column($shot['actions'], 'action_id');
        $operations = array_values(array_unique(array_filter(array_column($shot['actions'], 'operation'), 'is_string')));
        $previous = null;
        $index = [];

        foreach ((array) $plan['shots'] as $row) {
            $index[] = ['id' => $row['id'], 'scene' => $row['scene'], 'order' => $row['order'], 'previous_shot' => $previous]
                + array_intersect_key((array) $row['timeline'], array_flip(['film_start_ms', 'film_end_ms', 'start_frame', 'end_frame', 'frame_count']));
            $previous = $row['id'];
        }

        $parts = [];
        $connections = [];

        foreach ((array) $shot['appearance'] as $entry) {
            if (str_starts_with((string) $entry['ref'], 'part:')) {
                $parts[substr((string) $entry['ref'], 5)] = true;
            } elseif (str_starts_with((string) $entry['ref'], 'connection:')) {
                $connections[substr((string) $entry['ref'], 11)] = true;
            }
        }

        $design = (array) ($plan['content']['design'] ?? []);
        $typed = \App\Video\Moto\MotoShotFilmSource::typedCamera($shot);

        return [
            'version' => $typed ? self::VERSION_CAMERA : self::VERSION,
            'shot_id' => $shot['id'],
            'source_fingerprint' => $fingerprint,
            'film' => $plan['film'],
            'frame_policy' => $plan['frame_policy'],
            'shot' => $shot,
            'timeline_index' => $index,
            'action_ledger' => array_values(array_filter((array) $plan['ledger'], static fn (array $row): bool => in_array($row['action_id'], $ids, true))),
            'resources' => [
                'parts' => array_values(array_map(
                    static fn (array $part): array => array_intersect_key($part, array_flip(self::PART_KEYS)),
                    array_filter((array) ($design['parts'] ?? []), static fn (array $part): bool => isset($parts[(string) $part['id']])),
                )),
                'connections' => array_values(array_filter((array) ($design['connections'] ?? []), static fn (array $connection): bool => isset($connections[(string) $connection['id']]))),
            ],
            'execution_bindings' => [
                'catalog_version' => $plan['execution_catalog']['version'] ?? null,
                'actions' => array_values(array_map(static fn (array $action): array => array_intersect_key($action, array_flip(['action_id', 'operation', 'phase', 'execution', 'execution_gap'])), $shot['actions'])),
                'operations' => array_values(array_filter((array) ($plan['execution_catalog']['operations'] ?? []), static fn (array $operation): bool => in_array($operation['id'] ?? null, $operations, true))),
            ],
            ...($typed ? ['camera_bindings' => self::cameraBindings($shot, $assets, $requirements)] : []),
            'assets' => array_values($assets),
            'capabilities' => ['level' => self::level($requirements), 'requirements' => array_values($requirements)],
            'pins' => $fingerprints + ['sources' => $plan['sources'], 'versions' => $plan['versions'] ?? null, 'execution_gaps' =>array_values(array_filter((array) $plan['execution_gaps'], static fn (array $row): bool => in_array($row['source_action_id'], $ids, true)))]
                + ($typed ? ['camera_intent_hash' => $shot['camera']['intent_hash'] ?? null, 'camera_catalog' => $plan['versions']['camera_catalog'] ?? null] : []),
        ];
    }

    /**
     * What a shot needs from the plan alone, before any asset is looked up: the film profile the runtime plays, a
     * geometry for every prop and object it shows or aims at, a binding for every feature and zone the camera aims at,
     * and for every action a behaviour of the pinned catalog that performs it, whole in this shot.
     *
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $plan  the handoff
     * @return list<array{code: string, ref: string, required_for: string, state: string, message: string}>
     */
    public static function requirements(array $shot, array $plan): array
    {
        $profile = self::profileProblem($plan);
        $rows = [self::requirement('film_profile', 'film', 'layout', $profile === null ? 'ready' : 'unsupported', $profile ?? 'Profile phim được runtime 3D hỗ trợ.')];
        $aims = \App\Video\Moto\MotoShotFilmSource::typedCamera($shot)
            ? array_values(array_map('strval', array_column((array) ($shot['camera']['bindings'] ?? []), 'ref')))
            : array_values(array_unique(array_filter([(string) ($shot['camera']['target_ref'] ?? ''), ...array_column((array) ($shot['camera']['path'] ?? []), 'look_at_ref')])));

        foreach (array_values(array_unique([...(array) $shot['in_frame'], ...$aims])) as $ref) {
            if (str_starts_with($ref, 'prop:') || str_starts_with($ref, 'object:')) {
                $rows[] = self::requirement('geometry_profile', $ref, 'layout', 'missing', "{$ref} chưa có profile hoặc converter hình học — không thay bằng part mà nó tham khảo.");
            } elseif (str_starts_with($ref, 'feature:') || str_starts_with($ref, 'zone:')) {
                $rows[] = self::requirement('camera_binding', $ref, 'layout', 'missing', "Camera nhắm {$ref} chưa có điểm, vùng hình học hoặc binding tọa độ — không thay bằng tâm xe hay tâm địa điểm.");
            }
        }

        $behaviors = Moto3DBehaviorCatalog::ids();

        foreach ((array) $shot['actions'] as $action) {
            $ref = 'action:'.$action['action_id'];
            $behavior = $action['execution']['behavior_id'] ?? null;

            if ($action['phase'] !== 'whole') {
                $rows[] = self::requirement('action_continuation', $ref, 'full', 'unsupported', "{$action['action_id']} {$action['operation']} đi qua cut ({$action['phase']}, tiến độ {$action['progress_start_ms']}–{$action['progress_end_ms']}/{$action['duration_ms']} ms): runtime chưa giữ hình học trung gian qua cut, không chạy lại từ đầu.");
            } elseif (! is_string($behavior) || ! in_array($behavior, $behaviors, true)) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} chưa có behavior thực thi trong catalog đã ghim.");
            } elseif (($action['execution']['missing'] ?? []) !== [] || ($action['execution_gap'] ?? false) === true) {
                $rows[] = self::requirement('behavior', $ref, 'full', 'missing', "{$action['action_id']} {$action['operation']} còn thiếu binding hoặc converter mà nguồn đã ghi nhận.");
            } else {
                $rows[] = self::requirement('behavior', $ref, 'full', 'ready', "{$action['action_id']} {$action['operation']} có behavior {$behavior}.");
            }
        }

        return $rows;
    }

    /**
     * @param  string  $requiredFor  layout or full
     * @param  string  $state  ready, missing, unsupported or stale
     * @return array{code: string, ref: string, required_for: string, state: string, message: string}
     */
    public static function requirement(string $code, string $ref, string $requiredFor, string $state, string $message): array
    {
        return ['code' => $code, 'ref' => $ref, 'required_for' => $requiredFor, 'state' => $state, 'message' => $message];
    }

    /**
     * @param  list<array{required_for: string, state: string}>  $requirements
     * @return string blocked when a requirement of the layout is not ready, layout_only when the layout stands and a requirement of the full execution is not ready, full only when every requirement is ready
     */
    public static function level(array $requirements): string
    {
        $open = array_column(array_filter($requirements, static fn (array $row): bool => $row['state'] !== 'ready'), 'required_for');

        return match (true) {
            in_array('layout', $open, true) => 'blocked',
            $open !== [] => 'layout_only',
            default => 'full',
        };
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the handoff
     * @param  array<string, mixed>  $sources  the text sources alone: the token of the approved shot plan, the token of the scene plan it pinned, the hash of the environment the handoff states and the location. No id or hash of an image, a master or a model belongs here — those are assets
     * @param  list<array<string, mixed>>  $assets  every image, master and model node in use, with its ids and hash
     * @param  ?array{id: string, sha256: string}  $model  the 3D model in use
     * @return array{version: string, semantic_fingerprint: string, asset_fingerprint: string}
     */
    public static function fingerprints(array $shot, array $sources, array $assets, ?array $model): array
    {
        return [
            'version' => self::FINGERPRINTS,
            'semantic_fingerprint' => CanonicalJson::hash(['version' => self::FINGERPRINTS, 'shot' => $shot, 'sources' => $sources]),
            'asset_fingerprint' => CanonicalJson::hash(['version' => self::FINGERPRINTS, 'assets' => $assets, 'model' => $model === null ? null : ['id' => $model['id'], 'sha256' => $model['sha256']]]),
        ];
    }
}
