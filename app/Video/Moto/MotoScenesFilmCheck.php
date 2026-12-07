<?php

declare(strict_types=1);

namespace App\Video\Moto;

use InvalidArgumentException;

/**
 * The structure check of a film staging (moto-scenes-v4). The compact rows are decoded strictly: a row with another
 * number of cells, a cell that is not a string, or a one-row table with another number of rows is a schema failure,
 * never repaired. Then only what code can decide is checked: ids by their convention and once in their scope, every
 * reference to a record the run was sent or the answer declares, every coded cell one of the values of the operation
 * catalog the run pinned, the beats in script order once each, every beat and every use served by an action, the roles
 * and the number of actors of every action as its operation declares them, two rows that state the same key of a scene
 * at the same moment, and no reference its own anchor, parent or ancestor through the placements or the connections.
 * Whether the staging tells the story well is never judged here: RULE PASS confirms the structure only.
 */
final class MotoScenesFilmCheck
{
    public const VERSION = 'moto-scenes-check-v12';

    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const UNSCORED = 'UNSCORED';

    public const JUDGE = 'not_run';

    /** @var array<string, list<string>> the cells of every compact table, in their fixed order */
    public const COLUMNS = [
        'resources' => ['id', 'name', 'kind', 'design_ref', 'evidence_ref', 'basis'],
        'staging' => ['purpose', 'pace', 'emotion_start', 'emotion_end', 'set_brief', 'blocking'],
        'detail' => ['operation', 'hand', 'start_condition', 'end_condition', 'result'],
        'roles' => ['role', 'ref', 'basis'],
        'placements' => ['moment', 'subject_ref', 'location', 'zone', 'anchor_ref', 'relation', 'pose', 'presence', 'condition', 'evidence_ref', 'basis'],
        'states' => ['moment', 'subject_ref', 'property', 'value', 'evidence_ref', 'basis'],
        'connections' => ['action', 'child_ref', 'parent_ref', 'change', 'evidence_ref', 'basis'],
        'transition' => ['from_scene', 'kind', 'description', 'evidence_ref'],
        'conflicts' => ['scene', 'beat', 'action', 'blocking', 'evidence_ref', 'note'],
    ];

    /** @var list<string> the tables that hold exactly one row */
    public const SINGLE_ROW = ['staging', 'detail', 'transition'];

    /** @var string a cell whose information is needed and not resolved */
    public const UNKNOWN = 'unknown';

    /**
     * @param  ?array<string, mixed>  $response
     * @param  array<string, mixed>  $context  the check context of a moto-scenes-v4 run (MotoSceneFilmInput::build() and the format)
     * @param  list<array{code: string, path: string, message: string}>  $schema
     * @return array{version: string, format: string, verdict: string, status: ?string, error: ?string, schema: list<string>, issues: list<string>, warnings: list<string>, judge: string}
     */
    public static function evaluate(?array $response, array $context, array $schema): array
    {
        if ($response === null) {
            return self::result(self::UNSCORED, null, 'Phản hồi không đọc được JSON.');
        }

        if (($response['format'] ?? null) !== MotoContract::SCENES_FORMAT_V4) {
            return self::result(self::UNSCORED, null, 'Phản hồi không theo định dạng '.MotoContract::SCENES_FORMAT_V4.'.');
        }

        $status = is_string($response['status'] ?? null) ? $response['status'] : null;
        $schemaLines = array_map(static fn (array $v): string => trim($v['path'].' '.$v['message']), $schema);

        if ($schemaLines !== []) {
            return self::result(self::FAIL, $status, null, $schemaLines);
        }

        if ($status === 'fail') {
            return self::result(self::FAIL, $status, 'Model trả status fail: '.implode('; ', (array) ($response['flags'] ?? [])));
        }

        [$data, $errors] = self::read((array) $response['data']);

        if ($errors !== []) {
            return self::result(self::FAIL, $status, null, $errors);
        }

        $issues = self::issues($data, $status, $context);

        return self::result($issues === [] ? self::PASS : self::FAIL, $status, null, [], $issues);
    }

    /**
     * @param  array<string, mixed>  $data  the data of an answer that passed its schema
     * @return array<string, mixed> its rows read into named cells
     *
     * @throws InvalidArgumentException naming every row that cannot be read
     */
    public static function decode(array $data): array
    {
        [$decoded, $errors] = self::read($data);

        if ($errors !== []) {
            throw new InvalidArgumentException(implode('; ', $errors));
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: list<string>} the rows read into named cells, and every row that could not be read
     */
    private static function read(array $data): array
    {
        $errors = [];
        $rows = static function (mixed $values, string $table, string $path) use (&$errors): array {
            $columns = self::COLUMNS[$table];
            $read = [];

            foreach (is_array($values) ? array_values($values) : [] as $index => $row) {
                if (! is_array($row) || ! array_is_list($row) || count($row) !== count($columns) || count(array_filter($row, 'is_string')) !== count($columns)) {
                    $errors[] = "{$path}.{$index}: cần đúng ".count($columns).' ô chuỗi ('.implode(', ', $columns).').';

                    continue;
                }

                $read[] = array_combine($columns, $row);
            }

            if (in_array($table, self::SINGLE_ROW, true) && count(is_array($values) ? $values : []) !== 1) {
                $errors[] = "{$path}: cần đúng một hàng.";
            }

            return $read;
        };
        $scenes = [];

        foreach (array_values((array) ($data['scenes'] ?? [])) as $i => $scene) {
            $actions = [];

            foreach (array_values((array) $scene['actions']) as $j => $action) {
                $path = "data.scenes.{$i}.actions.{$j}";
                $actions[] = [
                    'id' => $action['id'],
                    'beat' => $action['beat'],
                    'use_ids' => array_values($action['use_ids']),
                    'actor_refs' => array_values($action['actor_refs']),
                    'subject_refs' => array_values($action['subject_refs']),
                    'evidence_refs' => array_values($action['evidence_refs']),
                    'detail' => $rows($action['detail'], 'detail', "{$path}.detail")[0] ?? null,
                    'roles' => $rows($action['roles'], 'roles', "{$path}.roles"),
                ];
            }

            $path = "data.scenes.{$i}";
            $scenes[] = [
                'id' => $scene['id'],
                'beats' => array_values($scene['beats']),
                'staging' => $rows($scene['staging'], 'staging', "{$path}.staging")[0] ?? null,
                'actions' => $actions,
                'placements' => $rows($scene['placements'], 'placements', "{$path}.placements"),
                'states' => $rows($scene['states'], 'states', "{$path}.states"),
                'connections' => $rows($scene['connections'], 'connections', "{$path}.connections"),
                'transition' => $rows($scene['transition'], 'transition', "{$path}.transition")[0] ?? null,
                'assumptions' => array_values($scene['assumptions']),
            ];
        }

        return [[
            'resources' => $rows($data['resources'] ?? [], 'resources', 'data.resources'),
            'scenes' => $scenes,
            'conflicts' => $rows($data['conflicts'] ?? [], 'conflicts', 'data.conflicts'),
        ], $errors];
    }

    /**
     * @param  array<string, mixed>  $data  the decoded data
     * @param  array<string, mixed>  $context
     * @return list<Finding>
     */
    private static function issues(array $data, ?string $status, array $context): array
    {
        $issues = [];
        $need = static function (string $code, string $message) use (&$issues): void {
            $issues[] = Finding::requirement("MotoScenesFilmCheck.{$code}", $message);
        };
        $catalog = (array) ($context['operations'] ?? []);
        $operations = MotoSceneOperations::operations($catalog);
        $vocabulary = static fn (string $list): array => MotoSceneOperations::values($catalog, $list);
        $properties = (array) ($catalog['vocabulary']['state_properties'] ?? []);
        $beatOrder = array_values(array_map(static fn (array $beat): string => (string) $beat['id'], (array) ($context['beats'] ?? [])));
        $position = array_flip($beatOrder);
        $characters = array_flip(array_map('strval', (array) ($context['characters'] ?? [])));
        $parts = array_flip(array_map('strval', (array) ($context['parts'] ?? [])));
        $features = array_flip(array_map('strval', (array) ($context['features'] ?? [])));
        $places = (array) ($context['locations'] ?? []);
        $uses = array_column((array) ($context['uses'] ?? []), null, 'id');
        $evidence = (array) ($context['evidence'] ?? []);
        $props = [];

        foreach ($data['resources'] as $resource) {
            $id = $resource['id'];

            if (preg_match('/^PR\d{2,}$/', $id) !== 1) {
                $need('1', "Resource \"{$id}\" không theo quy ước PR01, PR02, ….");
            }

            if (isset($props[$id])) {
                $need('2', "Resource {$id} khai hai lần.");
            }

            $props[$id] = true;

            if (trim($resource['name']) === '') {
                $need('3', "Resource {$id} không có tên.");
            }

            if (! in_array($resource['kind'], $vocabulary('resource_kinds'), true)) {
                $need('4', "Resource {$id}: kind \"{$resource['kind']}\" không có trong vocabulary.resource_kinds.");
            }

            if ($resource['design_ref'] !== '' && ! isset($parts[$resource['design_ref']]) && ! isset($features[$resource['design_ref']])) {
                $need('5', "Resource {$id}: design_ref \"{$resource['design_ref']}\" không phải part hay feature đã gửi.");
            }

            foreach (self::basisProblems($resource['evidence_ref'], $resource['basis'], $evidence, $vocabulary('basis')) as $problem) {
                $need('6', "Resource {$id}: {$problem}");
            }
        }

        $kindOf = static function (string $ref) use ($characters, $parts, $places, $props): ?array {
            if ($ref === 'vehicle') {
                return ['kind' => 'vehicle', 'location' => null];
            }

            if (preg_match('/^(character|part|prop):(.+)$/', $ref, $match) === 1) {
                $known = match ($match[1]) {
                    'character' => isset($characters[$match[2]]),
                    'part' => isset($parts[$match[2]]),
                    default => isset($props[$match[2]]),
                };

                return $known ? ['kind' => $match[1], 'location' => null] : null;
            }

            if (preg_match('#^object:([^/]+)/(.+)$#', $ref, $match) === 1 && in_array($match[2], (array) ($places[$match[1]]['objects'] ?? []), true)) {
                return ['kind' => 'object', 'location' => $match[1]];
            }

            return null;
        };
        $refProblem = static function (string $ref, array $kinds) use ($kindOf): ?string {
            $read = $kindOf($ref);

            if ($read === null) {
                return "\"{$ref}\" không phải tham chiếu có trong đầu vào hay resources";
            }

            return in_array($read['kind'], $kinds, true) ? null : "\"{$ref}\" là {$read['kind']}, cần ".implode('/', $kinds);
        };

        $seenBeats = [];
        $listed = [];
        $actionIds = [];
        $served = [];
        $usedIds = [];
        $sceneIds = [];

        foreach ($data['scenes'] as $index => $scene) {
            $sceneId = $scene['id'];
            $expected = sprintf('SC%02d', $index + 1);

            if ($sceneId !== $expected) {
                $need('10', "Scene thứ ".($index + 1)." mang id \"{$sceneId}\"; cần {$expected} theo thứ tự.");
            }

            $sceneIds[$sceneId] = array_values(array_map(static fn (array $action): string => $action['id'], $scene['actions']));

            if ($scene['beats'] === []) {
                $need('11', "{$sceneId} không có beat nào.");
            }

            foreach ($scene['beats'] as $beat) {
                if (! isset($position[$beat])) {
                    $need('12', "{$sceneId} nhắc beat {$beat}, không có trong kịch bản.");
                } elseif (isset($seenBeats[$beat])) {
                    $need('13', "Beat {$beat} nằm ở cả {$seenBeats[$beat]} và {$sceneId}.");
                } else {
                    $seenBeats[$beat] = $sceneId;
                    $listed[] = $beat;
                }
            }

            $issues = [
                ...$issues,
                ...self::sceneIssues($scene, $index, $data['scenes'][$index - 1]['id'] ?? null, $operations, $vocabulary, $properties, $position, $uses, $evidence, $places, $refProblem, $kindOf),
                ...self::placementLoops($scene, MotoSceneOperations::parentRelations($catalog)),
            ];

            foreach ($scene['actions'] as $action) {
                if (isset($actionIds[$action['id']])) {
                    $need('14', "Action {$action['id']} khai hai lần ({$actionIds[$action['id']]} và {$sceneId}).");
                }

                $actionIds[$action['id']] = $sceneId;
                $served[$action['beat']] = true;

                foreach ($action['use_ids'] as $use) {
                    $usedIds[$use] = true;
                }
            }
        }

        foreach ($beatOrder as $beat) {
            if (! isset($seenBeats[$beat])) {
                $need('15', "Beat {$beat} không nằm trong scene nào.");
            } elseif (! isset($served[$beat])) {
                $need('16', "Beat {$beat} không có action nào.");
            }
        }

        if ($listed !== array_values(array_filter($beatOrder, static fn (string $beat): bool => isset($seenBeats[$beat])))) {
            $need('17', 'Các beat trong scene không theo thứ tự kịch bản: '.implode(', ', $listed).'.');
        }

        foreach (array_keys($uses) as $use) {
            if (! isset($usedIds[$use])) {
                $need('18', "Use {$use} không được action nào phục vụ.");
            }
        }

        foreach ($data['conflicts'] as $index => $conflict) {
            $label = 'Conflict thứ '.($index + 1);

            if ($conflict['scene'] !== '' && ! isset($sceneIds[$conflict['scene']])) {
                $need('70', "{$label}: scene \"{$conflict['scene']}\" không có trong câu trả lời.");
            }

            if ($conflict['beat'] !== '' && ! isset($position[$conflict['beat']])) {
                $need('71', "{$label}: beat \"{$conflict['beat']}\" không có trong kịch bản.");
            }

            if ($conflict['action'] !== '' && (! isset($actionIds[$conflict['action']]) || ($conflict['scene'] !== '' && $actionIds[$conflict['action']] !== $conflict['scene']))) {
                $need('72', "{$label}: action \"{$conflict['action']}\" không có".($conflict['scene'] !== '' ? " trong {$conflict['scene']}" : ' trong câu trả lời').'.');
            }

            if (! in_array($conflict['blocking'], $vocabulary('blocking'), true)) {
                $need('73', "{$label}: blocking là \"{$conflict['blocking']}\"; cần đúng \"true\" hoặc \"false\".");
            }

            if ($conflict['evidence_ref'] !== '' && ! array_key_exists($conflict['evidence_ref'], $evidence)) {
                $need('74', "{$label}: evidence_ref \"{$conflict['evidence_ref']}\" không có trong chỉ mục dẫn chứng.");
            }

            if (trim($conflict['note']) === '') {
                $need('75', "{$label} không có note.");
            }
        }

        $blocking = array_filter($data['conflicts'], static fn (array $conflict): bool => $conflict['blocking'] === 'true') !== [];

        if ($status === 'ok' && $blocking) {
            $issues[] = Finding::requirement('MotoScenesFilmCheck.80', 'Còn xung đột chặn (blocking "true") nhưng status là ok.');
        }

        if ($status === 'partial' && ! $blocking) {
            $issues[] = Finding::note('MotoScenesFilmCheck.81', 'Status partial nhưng không còn xung đột chặn nào.');
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $scene  a decoded scene
     * @param  ?string  $previous  the id of the scene before it, null for the first
     * @param  array<string, array<string, mixed>>  $operations  the operations of the pinned catalog by id
     * @param  \Closure(string): list<string>  $vocabulary
     * @param  array<string, array<string, mixed>>  $properties  the state properties of the pinned catalog
     * @param  array<string, int>  $position  the place of each beat in the script
     * @param  array<string, array<string, mixed>>  $uses  the uses of the run by id
     * @param  array<string, array{path: string, value: mixed}>  $evidence  the evidence ids of the run with their paths and values
     * @param  array<string, array{zones: list<string>, objects: list<string>}>  $places  the locations of the run
     * @param  \Closure(string, list<string>): ?string  $refProblem
     * @param  \Closure(string): ?array{kind: string, location: ?string}  $kindOf
     * @return list<Finding>
     */
    private static function sceneIssues(array $scene, int $index, ?string $previous, array $operations, \Closure $vocabulary, array $properties, array $position, array $uses, array $evidence, array $places, \Closure $refProblem, \Closure $kindOf): array
    {
        $issues = [];
        $need = static function (string $code, string $message) use (&$issues): void {
            $issues[] = Finding::requirement("MotoScenesFilmCheck.{$code}", $message);
        };
        $sceneId = $scene['id'];
        $actionIds = array_values(array_map(static fn (array $action): string => $action['id'], $scene['actions']));
        $allKinds = MotoSceneOperations::REF_KINDS;
        $staging = $scene['staging'];

        if ($staging !== null) {
            foreach (['purpose', 'emotion_start', 'emotion_end', 'set_brief', 'blocking'] as $cell) {
                if (trim($staging[$cell]) === '') {
                    $need('20', "{$sceneId}.staging: ô {$cell} trống.");
                }
            }

            if (! in_array($staging['pace'], $vocabulary('paces'), true)) {
                $need('21', "{$sceneId}.staging: pace \"{$staging['pace']}\" không có trong vocabulary.paces.");
            }
        }

        $transition = $scene['transition'];

        if ($transition !== null) {
            if ($previous === null ? ($transition['from_scene'] !== '' || $transition['kind'] !== 'opening') : ($transition['from_scene'] !== $previous || $transition['kind'] === 'opening')) {
                $need('22', "{$sceneId}.transition: ".($previous === null ? 'scene đầu cần from_scene "" và kind opening.' : "cần from_scene {$previous} và kind khác opening."));
            }

            if (! in_array($transition['kind'], $vocabulary('transition_kinds'), true)) {
                $need('23', "{$sceneId}.transition: kind \"{$transition['kind']}\" không có trong vocabulary.transition_kinds.");
            }

            if (trim($transition['description']) === '') {
                $need('24', "{$sceneId}.transition không có description.");
            }

            if ($transition['evidence_ref'] !== '' && ! array_key_exists($transition['evidence_ref'], $evidence)) {
                $need('25', "{$sceneId}.transition: evidence_ref \"{$transition['evidence_ref']}\" không có trong chỉ mục dẫn chứng.");
            }
        }

        $last = -1;

        foreach ($scene['actions'] as $action) {
            $label = "{$sceneId}.{$action['id']}";

            if (preg_match('/^AC\d{2,}$/', $action['id']) !== 1) {
                $need('30', "Action \"{$action['id']}\" của {$sceneId} không theo quy ước AC01, AC02, ….");
            }

            if (! in_array($action['beat'], $scene['beats'], true)) {
                $need('31', "{$label}: beat {$action['beat']} không thuộc {$sceneId}.");
            } elseif (($position[$action['beat']] ?? -1) < $last) {
                $need('32', "{$label}: beat {$action['beat']} đứng sau một action của beat muộn hơn — action phải giữ thứ tự kịch bản.");
            } else {
                $last = $position[$action['beat']] ?? $last;
            }

            if ($action['use_ids'] === []) {
                $need('33', "{$label} không phục vụ use nào.");
            }

            foreach (self::repeated($action['use_ids']) as $use) {
                $need('34', "{$label}: use {$use} nhắc hai lần.");
            }

            foreach ($action['use_ids'] as $use) {
                if (! isset($uses[$use])) {
                    $need('35', "{$label}: use {$use} không có trong bảng use.");
                } elseif ($uses[$use]['beat'] !== $action['beat']) {
                    $need('36', "{$label}: use {$use} thuộc {$uses[$use]['beat']}, không thuộc {$action['beat']}.");
                }
            }

            if ($action['evidence_refs'] === []) {
                $need('37', "{$label} không dẫn chứng nào.");
            }

            foreach (array_unique($action['evidence_refs']) as $ref) {
                if (! array_key_exists($ref, $evidence)) {
                    $need('38', "{$label}: evidence \"{$ref}\" không có trong chỉ mục dẫn chứng.");
                }
            }

            foreach ([...self::repeated($action['actor_refs']), ...self::repeated($action['subject_refs']), ...self::repeated($action['evidence_refs'])] as $ref) {
                $need('39', "{$label}: \"{$ref}\" nhắc hai lần trong cùng danh sách.");
            }

            foreach ($action['subject_refs'] as $ref) {
                if (($problem = $refProblem($ref, $allKinds)) !== null) {
                    $need('40', "{$label}.subject_refs: {$problem}.");
                }
            }

            $issues = [...$issues, ...self::operationIssues($action, $label, $operations, $vocabulary, $refProblem)];
        }

        $moment = static function (string $value) use ($actionIds): bool {
            return in_array($value, ['start', 'end'], true)
                || (preg_match('/^(before|after):(.+)$/', $value, $match) === 1 && in_array($match[2], $actionIds, true));
        };
        $keys = [];

        foreach ($scene['placements'] as $row => $placement) {
            $label = "{$sceneId}.placements.{$row}";

            if (! $moment($placement['moment'])) {
                $need('50', "{$label}: moment \"{$placement['moment']}\" không phải start, end hay before:/after: một action của {$sceneId}.");
            }

            if (($problem = $refProblem($placement['subject_ref'], $allKinds)) !== null) {
                $need('51', "{$label}.subject_ref: {$problem}.");
            }

            if ($placement['presence'] !== self::UNKNOWN && ! in_array($placement['presence'], $vocabulary('presence'), true)) {
                $need('52', "{$label}: presence \"{$placement['presence']}\" không có trong vocabulary.presence.");
            }

            $location = $placement['location'];

            if ($location === '' ? $placement['presence'] !== 'absent' : ($location !== self::UNKNOWN && ! isset($places[$location]))) {
                $need('53', "{$label}: location \"{$location}\" ".($location === '' ? 'chỉ để trống khi presence là absent.' : 'không có trong đầu vào.'));
            }

            $known = isset($places[$location]);

            if ($placement['zone'] !== '' && $placement['zone'] !== self::UNKNOWN && (! $known || ! in_array($placement['zone'], $places[$location]['zones'], true))) {
                $need('54', "{$label}: zone \"{$placement['zone']}\" không thuộc {$location}.");
            }

            if ($placement['anchor_ref'] !== '' && $placement['anchor_ref'] !== self::UNKNOWN && ($problem = $refProblem($placement['anchor_ref'], $allKinds)) !== null) {
                $need('55', "{$label}.anchor_ref: {$problem}.");
            }

            if (($placement['anchor_ref'] === '') !== ($placement['relation'] === '')) {
                $need('56', "{$label}: anchor_ref và relation phải cùng trống hoặc cùng có giá trị.");
            }

            if ($placement['relation'] !== '' && $placement['relation'] !== self::UNKNOWN && ! in_array($placement['relation'], $vocabulary('relations'), true)) {
                $need('57', "{$label}: relation \"{$placement['relation']}\" không có trong vocabulary.relations.");
            }

            if ($placement['pose'] !== '' && $placement['pose'] !== self::UNKNOWN && ! in_array($placement['pose'], $vocabulary('poses'), true)) {
                $need('58', "{$label}: pose \"{$placement['pose']}\" không có trong vocabulary.poses.");
            }

            foreach (['subject_ref', 'anchor_ref'] as $cell) {
                $read = $kindOf($placement[$cell]);

                if ($known && $read !== null && $read['kind'] === 'object' && $read['location'] !== $location) {
                    $need('59', "{$label}.{$cell}: {$placement[$cell]} là vật của {$read['location']}, không phải của {$location}.");
                }
            }

            foreach (self::basisProblems($placement['evidence_ref'], $placement['basis'], $evidence, $vocabulary('basis')) as $problem) {
                $need('60', "{$label}: {$problem}");
            }

            $key = $placement['moment'].'|'.$placement['subject_ref'];

            if (isset($keys[$key])) {
                $need('61', "{$sceneId}: hai hàng placements cùng khai {$placement['subject_ref']} tại {$placement['moment']}.");
            }

            $keys[$key] = true;
        }

        $keys = [];

        foreach ($scene['states'] as $row => $state) {
            $label = "{$sceneId}.states.{$row}";

            if (! $moment($state['moment'])) {
                $need('62', "{$label}: moment \"{$state['moment']}\" không phải start, end hay before:/after: một action của {$sceneId}.");
            }

            $property = $properties[$state['property']] ?? null;

            if ($property === null) {
                $need('63', "{$label}: property \"{$state['property']}\" không có trong vocabulary.state_properties.");
            } else {
                if (($problem = $refProblem($state['subject_ref'], (array) $property['subject_kinds'])) !== null) {
                    $need('64', "{$label}.subject_ref: {$problem}.");
                }

                if ($state['value'] !== self::UNKNOWN && ! array_key_exists($state['value'], (array) $property['values'])) {
                    $need('65', "{$label}: value \"{$state['value']}\" không có trong giá trị của {$state['property']}.");
                }
            }

            foreach (self::basisProblems($state['evidence_ref'], $state['basis'], $evidence, $vocabulary('basis')) as $problem) {
                $need('66', "{$label}: {$problem}");
            }

            $key = $state['moment'].'|'.$state['subject_ref'].'|'.$state['property'];

            if (isset($keys[$key])) {
                $need('67', "{$sceneId}: hai hàng states cùng khai {$state['property']} của {$state['subject_ref']} tại {$state['moment']}.");
            }

            $keys[$key] = true;
        }

        $keys = [];

        foreach ($scene['connections'] as $row => $connection) {
            $label = "{$sceneId}.connections.{$row}";

            if (! in_array($connection['action'], $actionIds, true)) {
                $need('68', "{$label}: action \"{$connection['action']}\" không thuộc {$sceneId}.");
            }

            if (($problem = $refProblem($connection['child_ref'], ['part', 'prop'])) !== null) {
                $need('69', "{$label}.child_ref: {$problem}.");
            }

            if (($problem = $refProblem($connection['parent_ref'], ['part', 'object', 'vehicle', 'prop'])) !== null) {
                $need('69', "{$label}.parent_ref: {$problem}.");
            }

            if ($connection['child_ref'] === $connection['parent_ref']) {
                $need('84', "{$label}: child_ref và parent_ref cùng là {$connection['child_ref']} — một vật không gắn vào chính nó.");
            }

            if (! in_array($connection['change'], $vocabulary('connection_changes'), true)) {
                $need('76', "{$label}: change \"{$connection['change']}\" không có trong vocabulary.connection_changes.");
            }

            foreach (self::basisProblems($connection['evidence_ref'], $connection['basis'], $evidence, $vocabulary('basis')) as $problem) {
                $need('77', "{$label}: {$problem}");
            }

            $key = $connection['action'].'|'.$connection['child_ref'].'|'.$connection['parent_ref'];

            if (isset($keys[$key])) {
                $need('78', "{$sceneId}: hai hàng connections cùng khai {$connection['child_ref']} với {$connection['parent_ref']} ở {$connection['action']}.");
            }

            $keys[$key] = true;
        }

        $parents = [];

        foreach ($actionIds as $actionId) {
            $rows = array_values(array_filter($scene['connections'], static fn (array $connection): bool => $connection['action'] === $actionId));

            if ($rows === []) {
                continue;
            }

            foreach ($rows as $connection) {
                if ($connection['child_ref'] === $connection['parent_ref']) {
                    continue;
                }

                if ($connection['change'] === 'attach') {
                    $parents[$connection['child_ref']] = $connection['parent_ref'];
                } elseif ($connection['change'] === 'detach' && ($parents[$connection['child_ref']] ?? null) === $connection['parent_ref']) {
                    unset($parents[$connection['child_ref']]);
                }
            }

            foreach (self::cycles($parents, array_column($rows, 'child_ref')) as $cycle) {
                $need('87', "{$sceneId} sau {$actionId}: connections làm {$cycle[0]} thành tổ tiên của chính nó (".implode(' → ', $cycle).').');
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $scene  a decoded scene
     * @param  list<string>  $parentRelations  the placement relations that make the anchor the parent of the subject
     * @return list<Finding> a placement whose anchor is its own subject, and every loop the parent relations of the placements make at a moment of the scene; the moments are read in the order start, before and after each action in the order of the scene, end, and a placement holds until a later moment places its subject again
     */
    private static function placementLoops(array $scene, array $parentRelations): array
    {
        $issues = [];
        $sceneId = $scene['id'];

        foreach ($scene['placements'] as $row => $placement) {
            if ($placement['anchor_ref'] !== '' && $placement['anchor_ref'] === $placement['subject_ref']) {
                $issues[] = Finding::requirement('MotoScenesFilmCheck.86', "{$sceneId}.placements.{$row}: {$placement['subject_ref']} lấy chính nó làm anchor_ref.");
            }
        }

        $moments = ['start'];

        foreach ($scene['actions'] as $action) {
            $moments[] = "before:{$action['id']}";
            $moments[] = "after:{$action['id']}";
        }

        $moments[] = 'end';
        $parents = [];

        foreach ($moments as $moment) {
            $rows = array_values(array_filter($scene['placements'], static fn (array $placement): bool => $placement['moment'] === $moment));

            if ($rows === []) {
                continue;
            }

            foreach ($rows as $placement) {
                $anchor = $placement['anchor_ref'];

                if (in_array($placement['relation'], $parentRelations, true) && $anchor !== '' && $anchor !== self::UNKNOWN && $anchor !== $placement['subject_ref']) {
                    $parents[$placement['subject_ref']] = $anchor;
                } else {
                    unset($parents[$placement['subject_ref']]);
                }
            }

            foreach (self::cycles($parents, array_column($rows, 'subject_ref')) as $cycle) {
                $issues[] = Finding::requirement('MotoScenesFilmCheck.86', "{$sceneId} tại {$moment}: placements tạo vòng cha–con ".implode(' → ', $cycle).' ('.implode(', ', $parentRelations).').');
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, string>  $parents  the parent of each reference that has one
     * @param  list<string>  $changed  the references whose parent was just set: only a loop through one of them is new
     * @return list<list<string>> every loop of parents through a changed reference, each as the references it passes, the first repeated at the end
     */
    private static function cycles(array $parents, array $changed): array
    {
        $cycles = [];
        $done = [];

        foreach (array_keys($parents) as $start) {
            $path = [];
            $node = (string) $start;

            while (isset($parents[$node]) && ! isset($done[$node]) && ! in_array($node, $path, true)) {
                $path[] = $node;
                $node = $parents[$node];
            }

            $at = array_search($node, $path, true);

            if ($at !== false) {
                $cycle = array_slice($path, (int) $at);

                if (array_intersect($cycle, $changed) !== []) {
                    $cycles[] = [...$cycle, $node];
                }
            }

            foreach ($path as $visited) {
                $done[$visited] = true;
            }
        }

        return $cycles;
    }

    /**
     * @param  array<string, mixed>  $action  a decoded action
     * @param  array<string, array<string, mixed>>  $operations
     * @param  \Closure(string): list<string>  $vocabulary
     * @param  \Closure(string, list<string>): ?string  $refProblem
     * @return list<Finding> what the operation of the action needs of its detail, actors and roles
     */
    private static function operationIssues(array $action, string $label, array $operations, \Closure $vocabulary, \Closure $refProblem): array
    {
        $issues = [];
        $need = static function (string $code, string $message) use (&$issues): void {
            $issues[] = Finding::requirement("MotoScenesFilmCheck.{$code}", $message);
        };
        $detail = $action['detail'];

        if ($detail === null) {
            return [];
        }

        $operation = $operations[$detail['operation']] ?? null;

        if ($operation === null) {
            $need('41', "{$label}: operation \"{$detail['operation']}\" không có trong catalog.");

            return $issues;
        }

        $unknown = (array) $operation['detail_unknown_allowed'];
        $person = in_array('character', (array) $operation['actor_kinds'], true);

        if ($person ? ! in_array($detail['hand'], $vocabulary('hand'), true) && ! ($detail['hand'] === self::UNKNOWN && in_array('hand', $unknown, true)) : $detail['hand'] !== '') {
            $need('42', "{$label}: hand \"{$detail['hand']}\" không hợp lệ cho {$detail['operation']}".($person ? '.' : ' — operation không có người thực hiện, hand phải để trống.'));
        }

        foreach (['start_condition', 'end_condition', 'result'] as $cell) {
            if (trim($detail[$cell]) === '' || ($detail[$cell] === self::UNKNOWN && ! in_array($cell, $unknown, true))) {
                $need('43', "{$label}: {$cell} ".($detail[$cell] === self::UNKNOWN ? 'không được là unknown với '.$detail['operation'].'.' : 'trống.'));
            }
        }

        $actorKinds = (array) $operation['actor_kinds'];

        if (($action['actor_refs'] === []) !== ($actorKinds === [])) {
            $need('44', "{$label}: ".($actorKinds === [] ? "{$detail['operation']} không có người hay xe thực hiện, actor_refs phải rỗng." : 'actor_refs rỗng.'));
        } elseif (count($action['actor_refs']) !== (int) $operation['actor_count']) {
            $need('85', "{$label}: {$detail['operation']} có đúng {$operation['actor_count']} actor_refs, câu trả lời khai ".count($action['actor_refs']).'.');
        }

        foreach ($action['actor_refs'] as $ref) {
            if (($problem = $refProblem($ref, $actorKinds)) !== null) {
                $need('45', "{$label}.actor_refs: {$problem}.");
            }
        }

        $roles = array_column((array) $operation['staging_roles'], null, 'role');
        $given = [];

        foreach ($action['roles'] as $row) {
            $role = $roles[$row['role']] ?? null;

            if ($role === null) {
                $need('46', "{$label}: role \"{$row['role']}\" không phải staging role của {$detail['operation']}.");

                continue;
            }

            if (isset($given[$row['role']])) {
                $need('47', "{$label}: role {$row['role']} khai hai lần.");
            }

            $given[$row['role']] = $row['ref'];

            if ($row['ref'] === self::UNKNOWN ? ! $role['unknown_allowed'] : ($problem = $refProblem($row['ref'], (array) $role['ref_kinds'])) !== null) {
                $need('48', "{$label}: role {$row['role']} ".($row['ref'] === self::UNKNOWN ? 'không được là unknown.' : $problem.'.'));
            }

            if (! in_array($row['basis'], $vocabulary('basis'), true)) {
                $need('49', "{$label}: role {$row['role']} có basis \"{$row['basis']}\" không có trong vocabulary.basis.");
            }

            if ($row['ref'] !== self::UNKNOWN && $row['role'] !== $operation['actor_role'] && ! in_array($row['ref'], [...$action['actor_refs'], ...$action['subject_refs']], true)) {
                $need('79', "{$label}: {$row['ref']} của role {$row['role']} không có trong actor_refs hay subject_refs.");
            }
        }

        foreach ($roles as $name => $role) {
            if ($role['required'] && ! isset($given[$name])) {
                $need('82', "{$label}: thiếu role bắt buộc {$name} của {$detail['operation']}.");
            }
        }

        $actorRole = (string) $operation['actor_role'];

        if ($actorRole !== '' && isset($given[$actorRole]) && $given[$actorRole] !== self::UNKNOWN && ! in_array($given[$actorRole], $action['actor_refs'], true)) {
            $need('83', "{$label}: {$given[$actorRole]} của role {$actorRole} không có trong actor_refs.");
        }

        return $issues;
    }

    /**
     * @param  list<string>  $basis  the values of vocabulary.basis
     * @param  array<string, array{path: string, value: mixed}>  $evidence
     * @return list<string> why an evidence_ref and basis pair does not hold: an evidence id the index does not have, a basis outside the vocabulary, or basis source without evidence
     */
    private static function basisProblems(string $ref, string $value, array $evidence, array $basis): array
    {
        $problems = [];

        if ($ref !== '' && ! array_key_exists($ref, $evidence)) {
            $problems[] = "evidence_ref \"{$ref}\" không có trong chỉ mục dẫn chứng.";
        }

        if (! in_array($value, $basis, true)) {
            $problems[] = "basis \"{$value}\" không có trong vocabulary.basis.";
        } elseif ($value === 'source' && $ref === '') {
            $problems[] = 'basis source cần evidence_ref.';
        }

        return $problems;
    }

    /**
     * @param  list<string>  $values
     * @return list<string> every value the list holds more than once, once each
     */
    private static function repeated(array $values): array
    {
        return array_values(array_map('strval', array_keys(array_filter(array_count_values($values), static fn (int $count): bool => $count > 1))));
    }

    /**
     * @param  list<string>  $schema
     * @param  list<mixed>  $issues
     * @return array{version: string, format: string, verdict: string, status: ?string, error: ?string, schema: list<string>, issues: list<string>, warnings: list<string>, judge: string}
     */
    private static function result(string $verdict, ?string $status, ?string $error, array $schema = [], array $issues = []): array
    {
        return [
            'version' => self::VERSION,
            'format' => MotoContract::SCENES_FORMAT_V4,
            'verdict' => $verdict,
            'status' => $status,
            'error' => $error,
            'schema' => $schema,
            ...Finding::fields($issues, []),
            'judge' => self::JUDGE,
        ];
    }
}
