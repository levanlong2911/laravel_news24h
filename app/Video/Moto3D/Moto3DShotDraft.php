<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto\MotoShotFilmSource;
use App\Video\Moto\MotoWork;
use App\Video\Superyacht\Support\CanonicalJson;

/**
 * The Moto3DShotPlan document code writes for one approved shot before a model fills it in. SOURCE values are copied
 * from the approved shot, its scene and the approved environment (the length of the shot, the milliseconds of every
 * action step and camera segment, the focal length, the operating state, the footprints and heights of the objects of
 * the set, the size of the place); DERIVED values come from named formulas (the set as an instance of a template of
 * the 3D environment library, the kind of a camera function from the move of its segment, the variant and visibility
 * of each part from the work of the shot, the seed). Where a part stands at the first frame comes from the work
 * (held_parts.location) or its presentation, never from how far it is made. `fill` lists what only a model may
 * propose, `fixed` what the answer must give back unchanged. The draft writes no change of state of its own (no track,
 * no attachment); it tells the answer the last millisecond one can be seen, the time of the last frame an export renders.
 * `context` is what the check holds the answer to beyond the fixed values: the actors of every step, the engine and the
 * lights the shot ends on (operating_end), the height, distance, azimuth and elevation of the opening camera, and the
 * wheels of the model code cannot turn (unrigged_wheels), on which a plan may not move the vehicle.
 * A shot whose camera is typed (moto-shots-handoff-v2) is drafted under schema 1.1.0 at the frame rate of the film,
 * with camera.plan null and one still camera function over the whole shot that only lets the layout be solved; the
 * camera the shot plays is the compiled camera code attaches before the plan is stored, never this function.
 */
final class Moto3DShotDraft
{
    public const FORMAT = 'moto-3d-shot-plan-v1';

    public const SCHEMA_VERSION = '1.0.0';

    public const CONTRACT = 'moto/Moto3DShotPlan@1.0.0';

    public const SCHEMA_FILE = 'resources/ai/moto/3d/Moto3DShotPlan-1.0.0.schema.json';

    public const SCHEMA_ID = 'https://superyacht.local/schemas/Moto3DShotPlan';

    /** @var string the schema version of the plans of before of a shot whose camera is typed (moto-shots-handoff-v2): the plan of 1.0.0 at the frame rate of the film (24 or 30) with camera.plan, the compiled camera of the shot (Moto3DCameraPlan 1.0.0) the runtime plays instead of camera.start and camera.functions; read, never written: the camera compiler of now writes Moto3DCameraPlan 1.1.0, which only SCHEMA_VERSION_FILM carries */
    public const SCHEMA_VERSION_CAMERA = '1.1.0';

    public const CONTRACT_CAMERA = 'moto/Moto3DShotPlan@1.1.0';

    public const SCHEMA_FILE_CAMERA = 'resources/ai/moto/3d/Moto3DShotPlan-1.1.0.schema.json';

    /** @var string the schema version of the plans of before of a typed-camera shot: the plan of 1.1.0 whose compiled camera may be Moto3DCameraPlan 1.1.0, with the mill and cradle components and environment.film_set (the set code builds from the location of the film handoff, Moto3DFilmSet; null when none was built); read, never written */
    public const SCHEMA_VERSION_FILM_SET = '1.2.0';

    public const SCHEMA_FILE_FILM_SET = 'resources/ai/moto/3d/Moto3DShotPlan-1.2.0.schema.json';

    /** @var string the schema version of the plans of before of a typed-camera shot: the plan of 1.2.0 with initial_state.carried, the gear worn, the props held and the finished marks the shot opens with that no binding of it makes, each with where it comes from; read, never written */
    public const SCHEMA_VERSION_CARRIED = '1.3.0';

    public const SCHEMA_FILE_CARRIED = 'resources/ai/moto/3d/Moto3DShotPlan-1.3.0.schema.json';

    /** @var string the schema version of the plans of before of a typed-camera shot: the plan of 1.3.0 whose composition.required holds what the frames must show, read from the structured fields of the approved shot by the visibility rules of the film-set rules (Moto3DFilmShotSource::visibility()), each requirement with its id, source pointers, rule, runtime reference, scope, frame window, aggregation and checks, and the expected results it links; read, never written */
    public const SCHEMA_VERSION_REQUIRED = '1.4.0';

    public const SCHEMA_FILE_REQUIRED = 'resources/ai/moto/3d/Moto3DShotPlan-1.4.0.schema.json';

    /** @var string the schema version of the plans of before of a typed-camera shot: the plan of 1.4.0 whose requirements may measure the active region of a set object (region.kind active: the props the execution mounts on it that the source actions working with it use); read, never written */
    public const SCHEMA_VERSION_ACTIVE = '1.5.0';

    public const SCHEMA_FILE_ACTIVE = 'resources/ai/moto/3d/Moto3DShotPlan-1.5.0.schema.json';

    /** @var string the schema version of the plan of a typed-camera shot written now: the plan of 1.5.0 whose requirements on a part of the vehicle may measure the region of the part regions contract (region.kind span, lens or exposed, Moto3DFilmShotSource::visibility()) and whose every requirement is met on min_frames frames really measured */
    public const SCHEMA_VERSION_FILM = '1.6.0';

    public const CONTRACT_FILM = 'moto/Moto3DShotPlan@1.6.0';

    public const SCHEMA_FILE_FILM = 'resources/ai/moto/3d/Moto3DShotPlan-1.6.0.schema.json';

    /** @var string the schema version of the plan of a shot played in a floor plan of moto-locations-v7: the plan of 1.6.0 whose environment is the view of the environment the shot plan pinned (MotoEnvironmentBuilder::view()), named by environment.pin, with no film set; camera.plan and initial_state.carried are there only for a typed camera (typedCamera()) */
    public const SCHEMA_VERSION_LAYOUT = '1.7.0';

    public const SCHEMA_FILE_LAYOUT = 'resources/ai/moto/3d/Moto3DShotPlan-1.7.0.schema.json';

    /** @var list<string> the schema versions of a plan of the film contract (output.fps of the film, vehicle.distance_m, environment.film_set); a plan of a floor plan is asked by isFilm() */
    public const FILM_VERSIONS = [self::SCHEMA_VERSION_FILM_SET, self::SCHEMA_VERSION_CARRIED, self::SCHEMA_VERSION_REQUIRED, self::SCHEMA_VERSION_ACTIVE, self::SCHEMA_VERSION_FILM];

    /** @var list<string> the schema versions of a plan whose composition.required holds the requirements of visibility of the source (requirements()); a plan of a floor plan is asked by hasRequirements() */
    public const REQUIREMENT_VERSIONS = [self::SCHEMA_VERSION_REQUIRED, self::SCHEMA_VERSION_ACTIVE, self::SCHEMA_VERSION_FILM];

    /** @var list<string> the schema versions of a plan that carries the compiled camera of its shot (camera.plan); a plan of a floor plan is asked by typedCamera() */
    public const CAMERA_PLAN_VERSIONS = [self::SCHEMA_VERSION_CAMERA, ...self::FILM_VERSIONS];

    public const DRAFT_VERSION = 'moto-3d-shot-draft-v1';

    public const FPS = 24;

    public const WIDTH = 1080;

    public const HEIGHT = 1920;

    /** @var array{x: float, y: float, w: float, h: float} the frame a required subject stays inside, as fractions */
    public const SAFE_AREA = ['x' => 0.05, 'y' => 0.05, 'w' => 0.9, 'h' => 0.9];

    /**
     * @var array<string, string> the camera function that performs the move of a path segment of the shot plan (the moves of Phase 7; drone
     * names none, its function is filled): push and pull carry the camera toward or away from what it looks at (dolly), slide carries it
     * sideways (truck), pan and tilt turn it where it stands, orbit circles it round its subject, crane raises or lowers it on its boom, track
     * carries it along with a subject that moves (tracking: a fixed offset from the target the runtime places) — a track past a target that
     * holds still is STILL_TRACK (moveFunction())
     */
    public const MOVES = ['push' => 'dolly', 'pull' => 'dolly', 'slide' => 'truck', 'pan' => 'pan', 'tilt' => 'tilt', 'orbit' => 'orbit', 'crane' => 'crane', 'track' => 'tracking'];

    /** @var string the function of a track segment whose target holds still (stillTarget()): a tracking camera keeps its offset to its target, so on a target that never moves it never moves either; the camera travels past the subject from one point to another */
    public const STILL_TRACK = 'truck';

    /** @var list<string> the camera targets of the shot plan that move only with the vehicle: they hold still when the vehicle is stationary at the first and the last frame (the plan check then refuses the vehicle any path or speed) */
    public const VEHICLE_TARGETS = ['motorcycle', 'part'];

    /** @var list<string> the camera targets of the shot plan that never move */
    public const FIXED_TARGETS = ['place'];

    /** @var list<string> the presentations of a shot part that are the physical motorcycle or a physical part of it (source_placement: a part the film source places in the set, Moto3DFilmShotAdapter) */
    public const PHYSICAL = ['installed', 'being_made', 'awaiting_install', 'removed', 'source_placement'];

    /** @var list<string> engine states of the shot plan that run the engine at the first frame */
    public const ENGINE_ON = ['idling', 'running'];

    /**
     * @param  array<string, mixed>  $shot  the stored shot of the approved shot plan
     * @param  ?array<string, mixed>  $location  the approved location the shot stands in, null when it names none
     * @param  array{id: string, sha256: string, manifest: array<string, mixed>}  $model  the 3D model in use
     * @param  array<string, mixed>  $sources  the sources block of the plan
     * @param  list<array<string, mixed>>  $cast  Moto3DCharacterBody::cast() of the persons of the shot: each person's body and height read from the approved script; a body or a height the description does not state is an assumption of the plan, and context.bodies gives all of them. Empty: nothing is read and the plan assumes nothing of the persons (the draft of before)
     * @param  ?array{pin: array<string, mixed>, background: ?string, manifest: array<string, mixed>, assumptions: list<string>}  $layout  the floor plan the shot pinned (MotoLocationLayout::ofShot()); null builds the set from the place, as a shot planned before the floor plans does
     * @return array{document: array<string, mixed>, fixed: array{values: array<string, mixed>, items: list<array{list: string, key: string, value: array<string, mixed>, fields: ?list<string>}>}, fill: list<string>, gaps: list<string>, context: array<string, mixed>}
     */
    public static function build(string $projectId, array $shot, ?array $location, array $model, array $sources, array $cast = [], ?array $layout = null): array
    {
        $shot = Moto3DFilmShotAdapter::shot($shot, $model);

        $shotId = (string) $shot['id'];
        $gaps = [];
        $fill = [];
        $fixed = ['values' => [], 'items' => []];
        $steps = array_values(array_filter((array) ($shot['action_timeline'] ?? []), 'is_array'));
        $segments = array_values(array_filter((array) ($shot['camera']['path'] ?? []), 'is_array'));
        $duration = self::duration($shot, $steps, $segments);
        $typedCamera = isset($shot['native_source']) && MotoShotFilmSource::typedCamera((array) $shot['native_source']);
        $fps = $typedCamera ? (int) $shot['native_fps'] : self::FPS;
        $filmSet = $typedCamera && is_array($shot['film_set'] ?? null) ? $shot['film_set'] : null;

        if ($typedCamera) {
            $segments = [];
        }

        if ($duration === null) {
            $gaps[] = "Shot {$shotId} không cho thời lượng (render_duration_ms) — không lập được timeline.";
            $duration = 1;
        }

        $set = $layout !== null ? Moto3DEnvironmentCatalog::layoutInstance($layout) : Moto3DEnvironmentCatalog::instance($location, is_string($shot['environment']['background'] ?? null) && preg_match('/^BG[0-9]{2,3}$/', $shot['environment']['background']) === 1 ? $shot['environment']['background'] : null);
        $environment = $set['environment'];
        $envFixed = $set['fixed'];
        $gaps = [...$gaps, ...$set['gaps']];
        $people = self::people($shot, $steps);
        $presentation = self::presentation($shot);
        if (self::digitalRiderRequired($shot) && count(array_filter($environment['instance']['components'], static fn ($c) => $c['type']==='screen')) === 1) {
            foreach ($environment['instance']['components'] as &$component) {
                if ($component['type'] !== 'screen') continue;
                $component['params']['shows'] = 'vehicle_fit_model';
                $set['assumptions'][] = ['path'=>'environment.instance.components.'.$component['id'].'.params.shows',
                    'value'=>'vehicle_fit_model', 'basis'=>'The shot explicitly shows a model rider with feet flat. Display a neutral technical figure at the model seat and grip anchors; figure height 1.75 m is a production choice. This is screen content, not another person in the scene.'];
            }
            unset($component);
        }
        $vehiclePosition = self::supportPosition($shot, $set['supports']);
        $parts = self::partStates($shot, (array) ($model['manifest']['parts'] ?? []));

        foreach ($parts as $partId => $row) {
            if ($row['unplaced']) {
                $gaps[] = "Shot {$shotId} không cho biết {$partId} đang ở trên hay ngoài xe ở khung đầu (held_parts không ghi vị trí) — vị trí của nó là đề xuất.";
            }
        }

        $unrigged = Moto3DModelDraft::unriggedWheels((array) ($model['manifest'] ?? []));

        if ($unrigged !== []) {
            $gaps[] = 'Mô hình Moto 3D đang dùng không có trục quay cho bánh '.implode(', ', $unrigged).' (thiết kế thiếu điểm axle đủ toạ độ hoặc extent của bánh) — xe không di chuyển được trong kế hoạch này.';
        }

        $present = array_fill_keys(array_map('strval', array_keys($parts)), true);
        $opens = self::operating((array) ($shot['operating_start'] ?? []), $present);
        $ends = self::operating((array) ($shot['operating_end'] ?? []), $present);

        foreach (array_values(array_unique([...$opens['unbuilt'], ...$ends['unbuilt']])) as $light) {
            $gaps[] = "Shot {$shotId} ghi đèn {$light} nhưng mô hình 3D đang dùng không có part ".explode('-', $light)[0].' — trạng thái của đèn này không dựng được.';
        }

        $document = [
            'format' => self::FORMAT,
            'schema_version' => match (true) {
                $layout !== null => self::SCHEMA_VERSION_LAYOUT,
                $typedCamera => self::SCHEMA_VERSION_FILM,
                default => self::SCHEMA_VERSION,
            },
            'project_id' => $projectId,
            'shot_id' => $shotId,
            'revision' => 1,
            'model_id' => (string) $model['id'],
            'model_sha256' => 'sha256:'.$model['sha256'],
            'sources' => $sources,
            'output' => ['duration_ms' => $duration, 'fps' => $fps, 'width' => self::WIDTH, 'height' => self::HEIGHT, 'seed' => self::seed($projectId, $shotId)],
            'environment' => ! $typedCamera || $layout !== null ? $environment : $environment + ['film_set' => $filmSet === null ? null : ['pin' => $filmSet['pin'], 'registry' => array_values((array) $filmSet['registry'])]],
            'vehicle' => ['presentation' => $presentation, 'position' => $vehiclePosition ?? [0, 0, 0], 'heading_deg' => 0],
            'initial_state' => [
                'parts' => array_values(array_map(static fn (array $row): array => $row['state'], $parts)),
                'characters' => array_map(static fn (string $id): array => ['id' => $id, 'position' => [0, 0, 0], 'heading_deg' => 0, 'pose' => 'stand'], $people),
                'operating' => ['engine' => $opens['engine'] ?? 'off', 'lights' => $opens['lights']],
            ] + ($typedCamera ? ['carried' => ['worn' => [], 'held' => [], 'surfaces' => []]] : []),
            'tracks' => [],
            'actions' => self::actions($steps),
            'attachments' => [],
            'vehicle_motion' => ['path' => null, 'speed_keys' => [], 'lean_keys' => [], 'steer_keys' => []],
            'camera' => [
                'film_gauge_mm' => 36,
                'start' => ['position' => [0, Moto3DCoordinates::finite($shot['camera']['height_m'] ?? null) ? $shot['camera']['height_m'] : 0, 0], 'look_at' => [0, 0, 0], 'focal_mm' => Moto3DCoordinates::finite($shot['camera']['lens_mm'] ?? null) ? $shot['camera']['lens_mm'] : 35, 'focus_m' => null, 'aperture' => null],
                'functions' => self::functions($segments, $duration, self::stillTarget($shot)),
            ] + ($typedCamera ? ['plan' => null] : []),
            'composition' => ['required' => $typedCamera ? array_values((array) ($shot['native_visibility']['required'] ?? [])) : [], 'safe_area' => self::SAFE_AREA],
            'final_state' => ['parts' => [], 'characters' => []],
            'assumptions' => [...$set['assumptions'], ...Moto3DCharacterBody::assumptions(array_values(array_filter($cast, static fn (array $row): bool => in_array($row['id'], $people, true))), Moto3DBehaviorCompiler::HEIGHT_M)],
            'issues' => [],
        ];

        if (isset($shot['native_source'])) {
            foreach ((array) $shot['native_unplaced'] as $ref) {
                $gaps[] = $ref.' chưa có placement hoặc attachment ở khung đầu — không suy ra đã lắp từ thiết kế hoàn thiện.';
            }

            if ($opens['engine'] === null) {
                $document['assumptions'][] = ['path' => 'initial_state.operating.engine', 'value' => $document['initial_state']['operating']['engine'], 'basis' => 'Giá trị mặc định phục vụ dựng tham chiếu khi nguồn chưa xác lập trạng thái động cơ. Trạng thái nguồn vẫn là chưa xác lập; giá trị này không phải bằng chứng kịch bản yêu cầu tắt động cơ.'];
            }
        }

        foreach (['format', 'schema_version', 'project_id', 'shot_id', 'model_id', 'model_sha256', 'sources', 'output'] as $key) {
            $fixed['values']['/'.$key] = $document[$key];
        }

        foreach ($envFixed['values'] as $pointer => $value) {
            $fixed['values'][$pointer] = $value;
        }

        $fixed['items'] = [...$fixed['items'], ...$envFixed['items']];
        $fixed['values']['/vehicle/presentation'] = $presentation;
        $fixed['values']['/initial_state/operating'] = $document['initial_state']['operating'];
        $fixed['values']['/camera/film_gauge_mm'] = 36;
        $fixed['values']['/composition/safe_area'] = self::SAFE_AREA;

        if ($vehiclePosition !== null) {
            $fixed['values']['/vehicle/position'] = $vehiclePosition;
        } else {
            $fill[] = 'vehicle.position';
        }

        if (Moto3DCoordinates::finite($shot['camera']['lens_mm'] ?? null)) {
            $fixed['values']['/camera/start/focal_mm'] = $shot['camera']['lens_mm'];
        } else {
            $fill[] = 'camera.start.focal_mm';
            $gaps[] = "Shot {$shotId} không cho ống kính (lens_mm) — tiêu cự là giả định.";
        }

        foreach ($document['actions'] as $action) {
            $fixed['items'][] = ['list' => '/actions', 'key' => 'id', 'value' => $action, 'fields' => ['id', 'event_ids', 'start_ms', 'end_ms']];
        }

        foreach ($document['composition']['required'] as $requirement) {
            $fixed['items'][] = ['list' => '/composition/required', 'key' => 'id', 'value' => $requirement, 'fields' => array_values(array_diff(array_keys($requirement), ['links']))];
        }

        foreach ($document['camera']['functions'] as $function) {
            if ($function['segment_id'] !== null) {
                $fixed['items'][] = ['list' => '/camera/functions', 'key' => 'segment_id', 'value' => $function, 'fields' => $function['kind'] === null ? ['segment_id', 'start_ms', 'end_ms'] : ['segment_id', 'start_ms', 'end_ms', 'kind']];
            }
        }

        foreach ($parts as $row) {
            $fixed['items'][] = ['list' => '/initial_state/parts', 'key' => 'part_id', 'value' => $row['state'], 'fields' => $row['fields']];
        }

        foreach ($document['assumptions'] as $assumption) {
            $fixed['items'][] = ['list' => '/assumptions', 'key' => 'path', 'value' => $assumption, 'fields' => ['path', 'basis']];
        }

        foreach ($parts as $partId => $row) {
            if ($row['unplaced']) {
                $fill[] = "initial_state.parts.parent ({$partId}: on the motorcycle or off it, no source says)";
            }
        }

        $seen = (int) floor(self::lastFrameMs($duration, $fps));
        $fill = [...$fill, 'vehicle.heading_deg', 'initial_state.characters', 'initial_state.parts.parent (where a part off the motorcycle stands)', 'initial_state.parts.position', 'actions.kind', 'actions.object', 'actions.contacts', "tracks (a key of engine, light, variant or visible at {$seen} ms at the latest: the last frame rendered)", "attachments (each at {$seen} ms at the latest: the last frame rendered)", 'vehicle_motion', 'camera.start.position', 'camera.start.look_at', 'camera.functions.params', $typedCamera ? 'composition.required.links (the expected results each requirement links)' : 'composition.required', 'environment.instance.lights', 'environment.instance.components ('.Moto3DEnvironmentCatalog::offer((string) $environment['template_id'], $environment['catalog_sha256']).')', 'final_state', 'assumptions'];

        foreach ($document['camera']['functions'] as $function) {
            if ($function['kind'] === null) {
                $fill[] = 'camera.functions.kind ('.$function['segment_id'].')';
            }
        }

        $context = [
            'duration_ms' => $duration,
            'steps' => array_map(static fn (array $step): array => ['id' => (string) $step['id'], 'start_ms' => (int) $step['start_ms'], 'end_ms' => (int) $step['end_ms'], 'event_ids' => array_values(array_map('strval', (array) ($step['event_ids'] ?? []))), 'actor_ids' => array_values(array_map('strval', (array) ($step['actor_ids'] ?? [])))], $steps),
            'segments' => array_values(array_filter(array_map(static fn (array $segment): ?string => is_string($segment['id'] ?? null) ? $segment['id'] : null, $segments))),
            'characters' => $people,
            'off_vehicle' => array_values(array_keys(array_filter($parts, static fn (array $row): bool => $row['off']))),
            'on_vehicle' => array_values(array_keys(array_filter($parts, static fn (array $row): bool => $row['on']))),
            'stationary' => ($shot['operating_start']['vehicle_motion'] ?? null) === 'stationary' && ($shot['operating_end']['vehicle_motion'] ?? null) === 'stationary',
            'operating_end' => [
                'engine' => $ends['engine'],
                'lights' => $ends['lights'],
                'configurations' => array_values(array_filter((array) ($shot['operating_end']['configurations'] ?? []), 'is_string')),
            ],
            'environment' => $set['source'],
            'unrigged_wheels' => $unrigged,
            'camera' => [
                'height_m' => Moto3DCoordinates::finite($shot['camera']['height_m'] ?? null) ? (float) $shot['camera']['height_m'] : null,
                'distance_m' => Moto3DCoordinates::finite($shot['camera']['distance_m'] ?? null) ? (float) $shot['camera']['distance_m'] : null,
                'azimuth_deg' => Moto3DCoordinates::finite($shot['camera']['azimuth_deg'] ?? null) ? (float) $shot['camera']['azimuth_deg'] : null,
                'elevation_deg' => Moto3DCoordinates::finite($shot['camera']['elevation_deg'] ?? null) ? (float) $shot['camera']['elevation_deg'] : null,
            ],
        ];

        if (isset($shot['native_source'])) {
            $context['native_source'] = $shot['native_source'];
            $context['frame_allocation'] = $shot['native_source']['timeline'];
            $context['source_action_ids'] = array_column($steps, 'source_action_id', 'id');
            $context['renderer_defaults'] = $opens['engine'] === null ? ['engine' => ['value' => 'off', 'source_value' => null, 'basis' => 'runtime_only']] : [];
        }

        if ($cast !== []) {
            $context['bodies'] = array_column(array_map(static fn (array $row): array => ['id' => $row['id'], 'asset' => $row['asset'], 'body' => $row['body'], 'height_m' => $row['height_m'] ?? Moto3DBehaviorCompiler::HEIGHT_M, 'height_basis' => $row['height_m'] === null ? 'default' : 'source'], array_values(array_filter($cast, static fn (array $row): bool => in_array($row['id'], $people, true)))), null, 'id');
        }

        return ['document' => $document, 'fixed' => $fixed, 'fill' => $fill, 'gaps' => $gaps, 'context' => $context];
    }

    /**
     * @param  mixed  $document  a plan, as arrays or as the objects of its JSON
     * @return string the released schema file the plan is held to: the one of the schema_version it states
     */
    public static function schemaFile(mixed $document): string
    {
        $version = is_object($document) ? ($document->schema_version ?? null) : (is_array($document) ? ($document['schema_version'] ?? null) : null);

        return match ($version) {
            self::SCHEMA_VERSION_LAYOUT => self::SCHEMA_FILE_LAYOUT,
            self::SCHEMA_VERSION_FILM => self::SCHEMA_FILE_FILM,
            self::SCHEMA_VERSION_ACTIVE => self::SCHEMA_FILE_ACTIVE,
            self::SCHEMA_VERSION_REQUIRED => self::SCHEMA_FILE_REQUIRED,
            self::SCHEMA_VERSION_CARRIED => self::SCHEMA_FILE_CARRIED,
            self::SCHEMA_VERSION_FILM_SET => self::SCHEMA_FILE_FILM_SET,
            self::SCHEMA_VERSION_CAMERA => self::SCHEMA_FILE_CAMERA,
            default => self::SCHEMA_FILE,
        };
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return bool whether the plan is of a shot whose camera is typed, so that it carries camera.plan: by its schema version, and for a plan of a floor plan, which serves typed cameras, shots of before and the studio alike, by the key itself
     */
    public static function typedCamera(array $plan): bool
    {
        return self::holds($plan, self::CAMERA_PLAN_VERSIONS);
    }

    /** @param array<string, mixed> $plan @return bool whether the plan is of the film contract (FILM_VERSIONS, or a floor plan with a typed camera) */
    public static function isFilm(array $plan): bool
    {
        return self::holds($plan, self::FILM_VERSIONS);
    }

    /** @param array<string, mixed> $plan @return bool whether composition.required holds the requirements of visibility of the source (REQUIREMENT_VERSIONS, or a floor plan with a typed camera) */
    public static function hasRequirements(array $plan): bool
    {
        return self::holds($plan, self::REQUIREMENT_VERSIONS);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<string>  $versions
     */
    private static function holds(array $plan, array $versions): bool
    {
        $version = $plan['schema_version'] ?? null;

        return in_array($version, $versions, true) || ($version === self::SCHEMA_VERSION_LAYOUT && array_key_exists('plan', (array) ($plan['camera'] ?? [])));
    }

    /** @return string the hash of a plan, without what the server writes into it */
    public static function hash(array $document): string
    {
        return CanonicalJson::hash(array_diff_key($document, ['validation' => true]));
    }

    /** @return int the frames an export of a shot renders: frame n shows n × 1000 / fps ms, so the instant of the duration itself is never a frame */
    public static function frameCount(int $durationMs, int $fps = self::FPS): int
    {
        return intdiv($durationMs * $fps, 1000);
    }

    /** @return float the time of the last frame an export renders, in ms: the last instant a change of state can be seen */
    public static function lastFrameMs(int $durationMs, int $fps = self::FPS): float
    {
        return max(0, self::frameCount($durationMs, $fps) - 1) * 1000 / $fps;
    }

    /** @return int the noise seed of a shot: the same project and shot always give the same seed */
    public static function seed(string $projectId, string $shotId): int
    {
        return (int) (crc32($projectId.'|'.$shotId) & 0x7fffffff);
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @param  list<array<string, mixed>>  $segments
     * @return ?int the length of the shot as approved: its render length, else the end of its last step or segment
     */
    private static function duration(array $shot, array $steps, array $segments): ?int
    {
        if (is_int($shot['render_duration_ms'] ?? null) && $shot['render_duration_ms'] > 0) {
            return $shot['render_duration_ms'];
        }

        $ends = array_filter([...array_column($steps, 'end_ms'), ...array_column($segments, 'end_ms')], 'is_int');

        return $ends === [] ? null : max($ends);
    }

    /**
     * @param  array<string, list<array{position: list<float>}>>  $supports
     * @return ?list<float> on the top of the one object of the set that holds the motorcycle, when the shot names exactly one support kind and the set has exactly one object of it
     */
    private static function supportPosition(array $shot, array $supports): ?array
    {
        $named = array_values(array_unique(array_filter((array) ($shot['operating_start']['support_refs'] ?? []), 'is_string')));
        $found = array_values(array_filter($named, static fn (string $kind): bool => isset($supports[$kind])));

        if (count($found) !== 1 || count($supports[$found[0]]) !== 1) {
            return null;
        }

        return $supports[$found[0]][0]['position'];
    }

    /** @return string how the vehicle is shown: physical when a shot part is the motorcycle itself, a model on a screen or a drawing when every part is that, absent when the shot shows no part and does not aim at the motorcycle */
    private static function presentation(array $shot): string
    {
        $shown = array_values(array_filter(array_map(static fn (mixed $row): ?string => is_array($row) && is_string($row['presentation'] ?? null) ? $row['presentation'] : null, (array) ($shot['parts'] ?? []))));

        return match (true) {
            array_intersect($shown, self::PHYSICAL) !== [] => 'physical',
            $shown !== [] && array_unique($shown) === ['model'] => 'screen_model',
            $shown !== [] && array_unique($shown) === ['drawing'] => 'drawing',
            $shown !== [] => 'screen_model',
            in_array($shot['camera']['target'] ?? null, ['motorcycle', 'part'], true) => 'physical',
            default => 'absent',
        };
    }

    /**
     * @param  array<string, mixed>  $shot  a shot of the approved shot plan
     * @return list<string> the persons of the plan of the shot (people(), the ids initial_state.characters holds)
     */
    public static function persons(array $shot): array
    {
        if (\App\Video\Moto\MotoShotFilmSource::isShot($shot)) {
            $refs = [...(array) $shot['in_frame'], ...array_merge([], ...array_column((array) $shot['actions'], 'actor_refs'))];

            return array_values(array_unique(array_map(static fn (string $ref): string => substr($ref, 10), array_filter($refs, static fn (string $ref): bool => str_starts_with($ref, 'character:')))));
        }

        return self::people($shot, array_values(array_filter((array) ($shot['action_timeline'] ?? []), 'is_array')));
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<string> every person the shot shows or an action step names, in that order
     */
    private static function people(array $shot, array $steps): array
    {
        $ids = [];

        foreach ((array) ($shot['people'] ?? []) as $person) {
            if (is_array($person) && is_string($person['character'] ?? null)) {
                $ids[$person['character']] = true;
            }
        }

        foreach ($steps as $step) {
            foreach ((array) ($step['actor_ids'] ?? []) as $actor) {
                if (is_string($actor) && preg_match('/^CH[0-9]{2}$/', $actor) === 1) {
                    $ids[$actor] = true;
                }
            }
        }

        return array_values(array_filter(array_map('strval', array_keys($ids)), static fn (string $id): bool => preg_match('/^CH[0-9]{2}$/', $id) === 1));
    }

    /**
     * @param  list<array<string, mixed>>  $modelParts  the parts of the 3D model in use
     * @return array<string, array{state: array<string, mixed>, fields: list<string>, off: bool, on: bool, unplaced: bool}> by part present in the model, where it stands at the first frame: hidden when the shot lists it as absent; on or off the motorcycle as the work holds it (held_parts.location), else as its presentation says (installed is on, awaiting_install and removed are off); its in-work variant while the shot shows it being made (its presentation in the shot's parts, what the first frame shows; held_parts.status, the build state the work trace carries, only for a part the shot does not show). How far a part is made says nothing of where it is: a part being made that no source places is unplaced, and its parent is left to the answer
     */
    private static function partStates(array $shot, array $modelParts): array
    {
        $absent = array_flip(array_filter(array_map(static fn (mixed $row): ?string => is_array($row) ? ($row['part'] ?? null) : null, (array) ($shot['absent_parts'] ?? [])), 'is_string'));
        $held = array_filter((array) ($shot['held_parts'] ?? []), 'is_array');
        $shown = [];

        foreach ((array) ($shot['parts'] ?? []) as $row) {
            if (is_array($row) && is_string($row['part'] ?? null)) {
                $shown[$row['part']] = (string) ($row['presentation'] ?? '');
            }
        }

        $states = [];

        foreach ($modelParts as $part) {
            if (! is_array($part) || ($part['present'] ?? false) !== true) {
                continue;
            }

            $id = (string) $part['part_id'];
            $variants = array_column((array) ($part['variants'] ?? []), 'state_id');
            $hold = $held[$id] ?? null;
            $status = ($shown[$id] ?? '') !== '' ? $shown[$id] : (is_array($hold) ? (string) ($hold['status'] ?? '') : '');
            $made = $status === 'being_made' && in_array('being_made', $variants, true);
            $location = is_array($hold) && in_array($hold['location'] ?? null, [MotoWork::ON, MotoWork::OFF], true) ? $hold['location'] : match ($shown[$id] ?? null) {
                'installed' => MotoWork::ON,
                'awaiting_install', 'removed' => MotoWork::OFF,
                default => null,
            };
            $off = $location === MotoWork::OFF;
            $on = $location === MotoWork::ON;

            if (isset($absent[$id])) {
                $states[$id] = ['state' => ['part_id' => $id, 'parent' => 'vehicle', 'variant' => null, 'visible' => false], 'fields' => ['part_id', 'visible'], 'off' => false, 'on' => false, 'unplaced' => false];

                continue;
            }

            $states[$id] = [
                'state' => ['part_id' => $id, 'parent' => $off ? 'world' : 'vehicle', 'variant' => $made ? 'being_made' : null, 'visible' => true],
                'fields' => $off || $on || $status === 'being_made' ? ['part_id', 'variant', 'visible'] : ['part_id'],
                'off' => $off,
                'on' => $on,
                'unplaced' => $location === null && $status === 'being_made',
            ];
        }

        return $states;
    }

    /**
     * @param  array<string, mixed>  $operating  operating_start or operating_end of the shot
     * @param  array<string, true>  $present  the parts present in the 3D model in use, by id
     * @return array{engine: ?string, lights: list<array{part_id: string, on: bool}>, unbuilt: list<string>} the engine as "on" (idling, running) or "off", null when the shot gives none or one that is neither (starting); each part of the model the shot lists a light of (light_id Pnn-Lnn is a light of part Pnn), on when one of its lights is on; and the lights of the shot whose part the model does not have
     */
    private static function operating(array $operating, array $present): array
    {
        $engine = $operating['engine']['state'] ?? null;
        $lights = [];
        $unbuilt = [];

        foreach ((array) ($operating['lights'] ?? []) as $light) {
            $id = is_array($light) ? ($light['light_id'] ?? $light['part_id'] ?? $light['part'] ?? null) : null;

            if (! is_string($id) || preg_match('/^(P[0-9]{2,3})(-L[0-9]{2})?$/', $id, $match) !== 1) {
                continue;
            }

            if (! isset($present[$match[1]])) {
                $unbuilt[] = $id;

                continue;
            }

            $lights[$match[1]] = ($lights[$match[1]] ?? false) || ($light['state'] ?? null) === 'on';
        }

        return [
            'engine' => match (true) {
                in_array($engine, self::ENGINE_ON, true) => 'on',
                $engine === 'off' => 'off',
                default => null,
            },
            'lights' => array_map(static fn (string $part, bool $on): array => ['part_id' => $part, 'on' => $on], array_keys($lights), array_values($lights)),
            'unbuilt' => $unbuilt,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>> one action per step and actor, with the milliseconds and events of the step
     */
    private static function actions(array $steps): array
    {
        $actions = [];

        foreach ($steps as $step) {
            foreach (Moto3DFilmShotAdapter::stepActors($step) as $actor) {
                $actions[] = [
                    'id' => (string) $step['id'],
                    'event_ids' => array_values(array_map('strval', (array) ($step['event_ids'] ?? []))),
                    'actor' => $actor,
                    'kind' => 'stand',
                    'object' => null,
                    'start_ms' => (int) $step['start_ms'],
                    'end_ms' => (int) $step['end_ms'],
                    'contacts' => [],
                ];
            }
        }

        return $actions;
    }

    /**
     * @param  string  $move  the move of a segment of the approved camera path
     * @param  bool  $stillTarget  whether the camera target of the shot holds still over the shot (stillTarget())
     * @return ?string the camera function that performs the move (MOVES; a track past a still target: STILL_TRACK); null for a move that names none (drone, an unknown move)
     */
    public static function moveFunction(string $move, bool $stillTarget): ?string
    {
        return $move === 'track' && $stillTarget ? self::STILL_TRACK : (self::MOVES[$move] ?? null);
    }

    /**
     * @param  array<string, mixed>  $shot  the stored shot of the approved shot plan
     * @return bool whether the camera target of the shot holds still over it: the motorcycle or a part named as the target while the vehicle is stationary at the first and the last frame (operating_start / operating_end vehicle_motion), or a place; a person, a tool, a drawing, a screen or a model can be moved by the people of the shot
     */
    public static function stillTarget(array $shot): bool
    {
        $target = $shot['camera']['target'] ?? null;
        $stationary = ($shot['operating_start']['vehicle_motion'] ?? null) === 'stationary' && ($shot['operating_end']['vehicle_motion'] ?? null) === 'stationary';

        return in_array($target, self::FIXED_TARGETS, true) || (in_array($target, self::VEHICLE_TARGETS, true) && $stationary);
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     * @param  bool  $stillTarget  whether the camera target holds still over the shot (stillTarget())
     * @return list<array<string, mixed>> one camera function per segment of the approved path, with its milliseconds and the function that performs its move (moveFunction()); one static function over the shot when the path has no segment
     */
    private static function functions(array $segments, int $duration, bool $stillTarget): array
    {
        if ($segments === []) {
            return [['kind' => 'static', 'start_ms' => 0, 'end_ms' => $duration, 'params' => (object) [], 'segment_id' => null]];
        }

        return array_map(static fn (array $segment): array => [
            'kind' => is_string($segment['move'] ?? null) ? self::moveFunction($segment['move'], $stillTarget) : null,
            'start_ms' => (int) ($segment['start_ms'] ?? 0),
            'end_ms' => (int) ($segment['end_ms'] ?? $duration),
            'params' => (object) [],
            'segment_id' => is_string($segment['id'] ?? null) ? $segment['id'] : null,
        ], $segments);
    }

    /** Recognise only an explicit technical rider/feet-flat display; never infer a second physical person. */
    public static function digitalRiderRequired(array $shot): bool
    {
        $text = implode(' ', [(string) ($shot['purpose'] ?? ''), ...array_map(static fn (array $step): string => (string) ($step['action'] ?? '').' '.(string) ($step['result'] ?? ''), (array) ($shot['action_timeline'] ?? []))]);
        return self::presentation($shot) === 'screen_model' && preg_match('/\bmodel rider\b/i',$text) === 1 && preg_match('/\bfeet flat\b/i',$text) === 1;
    }
}
