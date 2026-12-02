<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Superyacht\Support\CanonicalJson;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Uri;
use Opis\JsonSchema\Validator;
use RuntimeException;

/**
 * The local asset store of the 3D runtime as released (Moto3DAssetCatalog-1.0.0.json): one record per file kept under ROOT
 * (id, version, kind, source, licence, path, sha256, dependencies, units, axes, bounds, fit, rig and bone map, points,
 * joints, clips) and, per theme, the sets that say what each asset stands for in a plan. A render request pins the records
 * a plan uses (pins(), format PINS_FORMAT) after their files, licences and compatibility pass (fileProblems()); the page
 * (public/assets/js/moto3d/asset-loader.js) loads exactly those files and checks their sha256 before it renders, and the
 * executor checks them again before it encodes (verify()). No table, no repository: the store is files and this class.
 */
final class Moto3DAssetCatalog
{
    public const FILE = 'resources/ai/moto/3d/Moto3DAssetCatalog-1.0.0.json';

    public const SCHEMA_FILE = 'resources/ai/moto/3d/Moto3DAssetCatalog-1.0.0.schema.json';

    public const SCHEMA_ID = 'https://superyacht.local/schemas/Moto3DAssetCatalog';

    public const FORMAT = 'moto-3d-asset-catalog-v1';

    /** @var string the format of the asset pins of a render request (render_request_json.assets) */
    public const PINS_FORMAT = 'moto-3d-asset-pins-v1';

    /** @var string where every file of the store lives, from the base of the repo */
    public const ROOT = 'public/assets/moto3d/assets';

    /** @var string the set of the moto scenes */
    public const MOTO_SET = 'moto';

    /** @var list<string> the glTF extensions a file may require: the ones the runtime reader (asset-loader.js) plays */
    public const EXTENSIONS = ['KHR_materials_unlit', 'KHR_texture_transform', 'KHR_materials_emissive_strength', 'KHR_mesh_quantization'];

    /** @var float how far the bounds a record gives may be from the bounds of its file, in metres */
    public const BOUNDS_TOLERANCE = 1e-5;

    /** @var int how far the length a record gives a clip may be from the clip of its file, in ms */
    public const CLIP_TOLERANCE_MS = 1;

    /** @var string a file or a licence file of a record is not on disk */
    public const MISSING = 'asset.file_missing';

    /** @var string a file is not the bytes its record pins (sha256 or length) */
    public const MISMATCH = 'asset.hash_mismatch';

    /** @var string the licence file of a record is missing or not the text its record pins */
    public const LICENSE = 'asset.license_invalid';

    /** @var string a file the runtime cannot play as its record says (format, extensions, bounds, rig, clips, joints) */
    public const INCOMPATIBLE = 'asset.incompatible';

    /** @var string the asset pins of a request are not a block this store made (format, schema, hash) */
    public const PINS_INVALID = 'asset.pins_invalid';

    /** @var string the catalogue does not pass its own check */
    public const CATALOG_INVALID = 'asset.catalog_invalid';

    /** @var array<string, list<string>> the asset kinds a target may be given */
    private const TARGET_KINDS = ['component' => ['environment', 'prop'], 'object' => ['environment', 'prop'], 'prop' => ['prop', 'environment'], 'character' => ['character']];

    /** @var ?array{json: string, document: array<string, mixed>, sha256: string} */
    private static ?array $loaded = null;

    private static ?string $file = null;

    private static ?string $root = null;

    /** @return string the file as released, line ends as LF */
    public static function json(): string
    {
        return self::load()['json'];
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        return self::load()['document'];
    }

    /** @return string "sha256:" and the hash of the file as released */
    public static function sha256(): string
    {
        return self::load()['sha256'];
    }

    /** @return string the version of the file */
    public static function version(): string
    {
        return (string) self::document()['version'];
    }

    /** @return array{version: string, sha256: string} the pin of the catalogue in the asset pins of a request */
    public static function pin(): array
    {
        return ['version' => self::version(), 'sha256' => self::sha256()];
    }

    /**
     * Points the store at another catalogue file or another directory of files (tests); null puts back the released one.
     *
     * @param  ?string  $file  a catalogue file, absolute or from the base of the repo
     * @param  ?string  $root  an absolute directory the paths of the records are read under
     */
    public static function useFiles(?string $file = null, ?string $root = null): void
    {
        self::$file = $file;
        self::$root = $root;
        self::$loaded = null;
    }

    /** @return string the absolute directory the paths of the records are read under */
    public static function rootDirectory(): string
    {
        return rtrim(self::$root ?? base_path(self::ROOT), '/\\');
    }

    /** @return ?array<string, mixed> the record of an asset, null when the store has none of that id */
    public static function asset(string $id): ?array
    {
        foreach ((array) self::document()['assets'] as $asset) {
            if (is_array($asset) && ($asset['id'] ?? null) === $id) {
                return $asset;
            }
        }

        return null;
    }

    /** @return list<string> the id of every asset, in the order of the file */
    public static function ids(): array
    {
        return array_values(array_map(static fn (array $asset): string => (string) $asset['id'], array_filter((array) self::document()['assets'], 'is_array')));
    }

    /** @return ?array{description: string, theme: string, bindings: list<array{target: string, asset: string}>} a set by name, null when there is none */
    public static function set(string $name): ?array
    {
        $set = self::document()['sets'][$name] ?? null;

        return is_array($set) ? $set : null;
    }

    /**
     * The check of the catalogue itself: its schema, one record per id, dependencies that exist and are not the record,
     * sets whose bindings name a component type of the environment catalogue or a prop of the prop catalogue (never one
     * object or one person of a project) and assets of a kind the target takes, and one asset per target in a set.
     *
     * @return list<array{code: string, path: string, message: string}>
     */
    public static function problems(): array
    {
        $document = self::document();
        $problems = array_map(static fn (string $error): array => Moto3DStructure::problem(self::CATALOG_INVALID, '', 'Schema: '.$error), Moto3DStructure::schemaErrors($document, self::SCHEMA_FILE, self::SCHEMA_ID));
        $ids = [];

        foreach ((array) ($document['assets'] ?? []) as $index => $asset) {
            $id = (string) ($asset['id'] ?? '');

            if (isset($ids[$id])) {
                $problems[] = Moto3DStructure::problem(self::CATALOG_INVALID, '/assets/'.$index.'/id', 'Kho tài nguyên 3D có hai bản ghi cùng mã '.$id.'.');
            }

            $ids[$id] = (string) ($asset['kind'] ?? '');
        }

        foreach ((array) ($document['assets'] ?? []) as $index => $asset) {
            $dependencies = array_map('strval', (array) ($asset['dependencies'] ?? []));

            if (count($dependencies) !== count(array_unique($dependencies))) {
                $problems[] = Moto3DStructure::problem(self::CATALOG_INVALID, '/assets/'.$index.'/dependencies', 'Tài nguyên '.$asset['id'].' kê một phụ thuộc hai lần.');
            }

            foreach ($dependencies as $position => $dependency) {
                if (! isset($ids[$dependency]) || $dependency === ($asset['id'] ?? null)) {
                    $problems[] = Moto3DStructure::problem(self::CATALOG_INVALID, '/assets/'.$index.'/dependencies/'.$position, 'Tài nguyên '.$asset['id'].' phụ thuộc '.$dependency.', không có trong kho (hoặc là chính nó).');
                }
            }
        }

        foreach ((array) ($document['sets'] ?? []) as $name => $set) {
            $targets = [];

            foreach ((array) ($set['bindings'] ?? []) as $index => $binding) {
                $path = '/sets/'.$name.'/bindings/'.$index;
                $problem = self::bindingProblem((array) $binding, $ids, true);

                if ($problem !== null) {
                    $problems[] = Moto3DStructure::problem(self::CATALOG_INVALID, $path, $problem);
                }

                if (isset($targets[(string) ($binding['target'] ?? '')])) {
                    $problems[] = Moto3DStructure::problem(self::CATALOG_INVALID, $path.'/target', 'Bộ '.$name.' gán hai tài nguyên cho '.$binding['target'].'.');
                }

                $targets[(string) ($binding['target'] ?? '')] = true;
            }
        }

        return $problems;
    }

    /**
     * The bindings of a set (or the ones given) that apply to a plan: each with the things of the plan it gives its asset to
     * (applies_to: component:<id>, tool:<id>, character:CHnn, sorted). A thing two bindings name takes the more specific one
     * (object over component, character:CHnn over a role over character:*; the first one on a tie).
     *
     * @param  list<array{target: string, asset: string}>  $bindings
     * @param  array<string, mixed>  $plan  a 3D shot plan (Moto3DShotPlan@1.0.0)
     * @param  ?array<string, mixed>  $execution  its execution, null for a plan without one
     * @param  array<string, string>  $roles  the role a caller gives each person (CHnn → role), for character:<role> bindings
     * @return list<array{target: string, asset: string, applies_to: list<string>}> in the order of the bindings, the ones that apply to nothing left out
     */
    public static function select(array $bindings, array $plan, ?array $execution, array $roles = []): array
    {
        $components = [];

        foreach ((array) ($plan['environment']['instance']['components'] ?? []) as $component) {
            if (is_array($component) && is_string($component['id'] ?? null)) {
                $components[$component['id']] = (string) ($component['type'] ?? '');
            }
        }

        $resources = [];

        foreach ((array) ($execution['resources'] ?? []) as $resource) {
            if (is_array($resource) && is_string($resource['id'] ?? null)) {
                $resources[$resource['id']] = (string) ($resource['prop_id'] ?? '');
            }
        }

        $people = [];

        foreach ((array) ($plan['initial_state']['characters'] ?? []) as $character) {
            if (is_array($character) && is_string($character['id'] ?? null)) {
                $people[] = $character['id'];
            }
        }

        $claims = [];

        foreach (array_values($bindings) as $index => $binding) {
            [$kind, $name] = array_pad(explode(':', (string) ($binding['target'] ?? ''), 2), 2, '');
            $things = match ($kind) {
                'component' => array_map(static fn (string $id): array => ['component:'.$id, 1], array_keys(array_filter($components, static fn (string $type): bool => $type === $name))),
                'object' => isset($components[$name]) ? [['component:'.$name, 2]] : [],
                'prop' => array_map(static fn (string $id): array => [$id, 1], array_keys(array_filter($resources, static fn (string $prop): bool => $prop === $name))),
                'character' => match (true) {
                    $name === '*' => array_map(static fn (string $id): array => ['character:'.$id, 1], $people),
                    preg_match('/^CH[0-9]{2}$/', $name) === 1 => in_array($name, $people, true) ? [['character:'.$name, 3]] : [],
                    default => array_map(static fn (string $id): array => ['character:'.$id, 2], array_values(array_filter($people, static fn (string $id): bool => ($roles[$id] ?? null) === $name))),
                },
                default => [],
            };

            foreach ($things as [$thing, $rank]) {
                if (! isset($claims[$thing]) || $claims[$thing][1] < $rank) {
                    $claims[$thing] = [$index, $rank];
                }
            }
        }

        $selected = [];

        foreach (array_values($bindings) as $index => $binding) {
            $applies = array_keys(array_filter($claims, static fn (array $claim): bool => $claim[0] === $index));
            sort($applies, SORT_STRING);

            if ($applies !== []) {
                $selected[] = ['target' => (string) $binding['target'], 'asset' => (string) $binding['asset'], 'applies_to' => $applies];
            }
        }

        return $selected;
    }

    /**
     * The asset pins of a render request of a plan: the bindings of the set that apply to it, the records of their assets and
     * of every dependency (sorted by id, as the catalogue holds them), the catalogue pin and the hash of the block. Nothing on
     * disk is read here; fileProblems() of every pinned record is the check before a request pins it.
     *
     * @param  string|list<array{target: string, asset: string}>  $set  a set name, or the bindings of a theme given by its config
     * @param  array<string, mixed>  $plan
     * @param  ?array<string, mixed>  $execution
     * @param  array<string, string>  $roles  see select()
     * @param  ?array<string, mixed>  $people  Moto3DCharacterBody::people() of the persons of the plan: kept as `people` for the persons a character binding applies to, null for none
     * @return ?array<string, mixed> the block (PINS_FORMAT), null when no binding applies to the plan
     *
     * @throws InvalidArgumentException in Vietnamese when the set is unknown, a binding is not one the store can give, a pinned asset is not in the store, or a person is bound to an asset other than the one its people row names
     */
    public static function pins(string|array $set, array $plan, ?array $execution, array $roles = [], ?array $people = null): ?array
    {
        $name = is_string($set) ? $set : null;
        $bindings = is_string($set) ? ((self::set($set) ?? throw new InvalidArgumentException('Kho tài nguyên 3D không có bộ '.$set.'.'))['bindings']) : $set;
        $kinds = array_column(array_map(static fn (array $asset): array => [(string) $asset['id'], (string) $asset['kind']], array_filter((array) self::document()['assets'], 'is_array')), 1, 0);

        foreach ($bindings as $index => $binding) {
            if (($problem = self::bindingProblem(is_array($binding) ? $binding : [], $kinds)) !== null) {
                throw new InvalidArgumentException('Gán tài nguyên 3D số '.$index.': '.$problem);
            }
        }

        $selected = self::select(array_values($bindings), $plan, $execution, $roles);

        if ($selected === []) {
            return null;
        }

        $records = [];
        $queue = array_column($selected, 'asset');

        while ($queue !== []) {
            $id = (string) array_shift($queue);

            if (isset($records[$id])) {
                continue;
            }

            $records[$id] = self::asset($id) ?? throw new InvalidArgumentException('Kho tài nguyên 3D không có tài nguyên '.$id.'.');
            array_push($queue, ...array_map('strval', (array) $records[$id]['dependencies']));
        }

        ksort($records, SORT_STRING);
        $block = ['format' => self::PINS_FORMAT, 'catalog' => self::pin(), 'set' => $name, 'root' => self::ROOT, 'bindings' => $selected, 'assets' => array_values($records)];
        $drawn = [];

        foreach ($selected as $binding) {
            foreach ($binding['applies_to'] as $thing) {
                if (str_starts_with($thing, 'character:')) {
                    $drawn[substr($thing, 10)] = $binding['asset'];
                }
            }
        }

        $rows = [];

        foreach ((array) ($people['characters'] ?? []) as $row) {
            if (is_array($row) && isset($drawn[(string) ($row['id'] ?? '')])) {
                if ($drawn[$row['id']] !== ($row['asset'] ?? null)) {
                    throw new InvalidArgumentException('Người '.$row['id'].' được gán tài nguyên 3D '.$drawn[$row['id']].' nhưng thân đọc từ kịch bản là '.json_encode($row['asset'] ?? null).'.');
                }

                $rows[] = $row;
            }
        }

        if ($rows !== []) {
            $block['people'] = ['rules' => $people['rules'], 'default_body' => $people['default_body'], 'characters' => $rows];
        }

        return $block + ['sha256' => CanonicalJson::hash($block)];
    }

    /**
     * Every problem of the files of the pinned records before a request pins them: each file and its licence file on disk
     * at the hash and length the record gives, and each file one the runtime plays as the record says (compatible()).
     *
     * @param  array<string, mixed>  $pins  pins()
     * @return list<array{code: string, path: string, message: string, asset_id: string}>
     */
    public static function pinProblems(array $pins): array
    {
        $problems = [];

        foreach ((array) ($pins['assets'] ?? []) as $index => $record) {
            foreach (self::fileProblems((array) $record, true) as $problem) {
                $problems[] = ['path' => '/assets/'.$index.$problem['path']] + $problem;
            }
        }

        return $problems;
    }

    /**
     * The check of the executor on the asset pins of a request, before it renders and again before it encodes: the block is
     * one this store made (format, schema, hash of the block) and every file and licence file is on disk at its hash.
     *
     * @param  mixed  $pins  render_request_json.assets as decoded
     * @return list<array{code: string, path: string, message: string, asset_id: ?string}> empty when the pinned files are there as pinned
     */
    public static function verify(mixed $pins): array
    {
        if (! is_array($pins)) {
            return [['code' => self::PINS_INVALID, 'path' => '/assets', 'message' => 'Yêu cầu ghim tài nguyên 3D không phải một khối '.self::PINS_FORMAT.'.', 'asset_id' => null]];
        }

        $errors = self::pinsSchemaErrors($pins);

        if ($errors !== []) {
            return [['code' => self::PINS_INVALID, 'path' => '/assets', 'message' => 'Khối ghim tài nguyên 3D sai schema — '.implode('; ', array_slice($errors, 0, 3)).'.', 'asset_id' => null]];
        }

        $block = $pins;
        unset($block['sha256']);

        if (! hash_equals(CanonicalJson::hash($block), (string) $pins['sha256'])) {
            return [['code' => self::PINS_INVALID, 'path' => '/assets/sha256', 'message' => 'Khối ghim tài nguyên 3D khác mã băm nó mang — không dựng từ khối đã bị sửa.', 'asset_id' => null]];
        }

        $problems = [];

        foreach ((array) $pins['assets'] as $index => $record) {
            foreach (self::fileProblems((array) $record, false) as $problem) {
                $problems[] = ['path' => '/assets/assets/'.$index.$problem['path']] + $problem;
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $record  a record of the store
     * @param  bool  $compatible  whether the file is also read for compatible()
     * @return list<array{code: string, path: string, message: string, asset_id: string}> the file and its licence file missing or off their pins, and, when asked, what the runtime cannot play
     */
    public static function fileProblems(array $record, bool $compatible = true): array
    {
        $id = (string) ($record['id'] ?? '?');
        $problems = [];
        $add = static function (string $code, string $path, string $message) use (&$problems, $id): void {
            $problems[] = ['code' => $code, 'path' => $path, 'message' => $message, 'asset_id' => $id];
        };
        $file = self::absolute((string) ($record['path'] ?? ''));

        if ($file === null || ! is_file($file)) {
            $add(self::MISSING, '/path', 'Thiếu file '.($record['path'] ?? '?').' của tài nguyên 3D '.$id.' trong '.self::ROOT.' — không dựng thay bằng hình khối.');
        } else {
            $sha = 'sha256:'.hash_file('sha256', $file);

            if (! hash_equals((string) ($record['sha256'] ?? ''), $sha) || filesize($file) !== (int) ($record['bytes'] ?? -1)) {
                $add(self::MISMATCH, '/sha256', 'File '.$record['path'].' của tài nguyên 3D '.$id.' khác bản đã ghim (ghim '.substr((string) ($record['sha256'] ?? ''), 7, 12).', '.(int) ($record['bytes'] ?? 0).' byte; trên đĩa '.substr($sha, 7, 12).', '.filesize($file).' byte).');
            } elseif ($compatible) {
                foreach (self::compatible($record, $file) as [$path, $message]) {
                    $add(self::INCOMPATIBLE, $path, 'Tài nguyên 3D '.$id.': '.$message.'.');
                }
            }
        }

        $license = self::absolute((string) ($record['license']['file'] ?? ''));

        if ($license === null || ! is_file($license)) {
            $add(self::LICENSE, '/license/file', 'Thiếu file giấy phép '.($record['license']['file'] ?? '?').' của tài nguyên 3D '.$id.'.');
        } elseif (! hash_equals((string) ($record['license']['sha256'] ?? ''), 'sha256:'.hash('sha256', str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($license))))) {
            $add(self::LICENSE, '/license/sha256', 'File giấy phép '.$record['license']['file'].' của tài nguyên 3D '.$id.' khác bản đã ghim.');
        }

        return $problems;
    }

    /**
     * @param  list<array{code: string, path: string, message: string}>  $problems
     * @return string the first problems as one Vietnamese line
     */
    public static function text(array $problems): string
    {
        $lines = array_map(static fn (array $problem): string => '['.$problem['code'].'] '.$problem['message'], array_slice($problems, 0, 4));

        return implode(' | ', $lines).(count($problems) > 4 ? ' | và '.(count($problems) - 4).' lỗi nữa' : '');
    }

    /**
     * The JSON of a GLB file (glTF 2.0 binary): header, version and the JSON chunk; the binary chunk is not read.
     *
     * @return array{json: array<string, mixed>, length: int}
     *
     * @throws RuntimeException when the file is not a GLB of glTF 2.0
     */
    public static function glb(string $file): array
    {
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            throw new RuntimeException('không mở được file');
        }

        try {
            $header = (string) fread($handle, 20);

            if (strlen($header) < 20 || substr($header, 0, 4) !== 'glTF') {
                throw new RuntimeException('không phải file GLB (thiếu mã glTF ở đầu)');
            }

            $values = unpack('Vversion/Vlength/VjsonLength/VjsonType', substr($header, 4, 16));

            if ($values['version'] !== 2 || $values['jsonType'] !== 0x4E4F534A || $values['length'] !== filesize($file) || $values['jsonLength'] < 2) {
                throw new RuntimeException('GLB không phải glTF 2.0 hợp lệ (phiên bản '.$values['version'].', độ dài khai '.$values['length'].')');
            }

            $json = json_decode((string) fread($handle, $values['jsonLength']), true, 512);

            if (! is_array($json)) {
                throw new RuntimeException('khối JSON của GLB không đọc được');
            }

            return ['json' => $json, 'length' => (int) $values['length']];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $gltf  the JSON of a glTF 2.0 file
     * @return ?array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} the box of every POSITION of the default scene at rest: the accessor bounds through the node matrices; a skinned mesh in the frame of the scene, as its joints at rest put it; null without a mesh
     */
    public static function bounds(array $gltf): ?array
    {
        $nodes = (array) ($gltf['nodes'] ?? []);
        $scene = (array) (($gltf['scenes'] ?? [])[(int) ($gltf['scene'] ?? 0)] ?? []);
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        $walk = function (int $index, array $parent, int $depth) use (&$walk, $nodes, $gltf, &$min, &$max): void {
            $node = (array) ($nodes[$index] ?? []);

            if ($depth > 64 || $node === []) {
                return;
            }

            $world = self::multiply($parent, self::matrix($node));

            if (isset($node['mesh'])) {
                $frame = isset($node['skin']) ? self::identity() : $world;

                foreach ((array) ($gltf['meshes'][(int) $node['mesh']]['primitives'] ?? []) as $primitive) {
                    $accessor = (array) ($gltf['accessors'][(int) ($primitive['attributes']['POSITION'] ?? -1)] ?? []);

                    if (! is_array($accessor['min'] ?? null) || ! is_array($accessor['max'] ?? null)) {
                        continue;
                    }

                    for ($corner = 0; $corner < 8; $corner++) {
                        $point = [($corner & 1) ? $accessor['max'][0] : $accessor['min'][0], ($corner & 2) ? $accessor['max'][1] : $accessor['min'][1], ($corner & 4) ? $accessor['max'][2] : $accessor['min'][2]];
                        $at = self::transform($frame, $point);

                        for ($axis = 0; $axis < 3; $axis++) {
                            $min[$axis] = min($min[$axis], $at[$axis]);
                            $max[$axis] = max($max[$axis], $at[$axis]);
                        }
                    }
                }
            }

            foreach ((array) ($node['children'] ?? []) as $child) {
                $walk((int) $child, $world, $depth + 1);
            }
        };

        foreach ((array) ($scene['nodes'] ?? []) as $root) {
            $walk((int) $root, self::identity(), 0);
        }

        return is_finite($min[0]) ? ['min' => $min, 'max' => $max] : null;
    }

    /**
     * What keeps the runtime from playing a file as its record says: for a GLB, glTF 2.0, every required extension one the
     * reader plays, every buffer and image inside the file (PNG or JPEG), triangles only, no cubic spline sampler, bounds and
     * size as the record gives them, the rig (a skin, the root bone and every bone of the map in the file, the bone count),
     * every clip in the file at its length, every joint node and point bone in the file; for an image, its signature.
     *
     * @param  array<string, mixed>  $record
     * @return list<array{0: string, 1: string}> [pointer in the record, Vietnamese reason]
     */
    private static function compatible(array $record, string $file): array
    {
        $type = (string) ($record['media_type'] ?? '');

        if ($type !== 'model/gltf-binary') {
            $head = (string) file_get_contents($file, false, null, 0, 16);
            $ok = match ($type) {
                'image/png' => str_starts_with($head, "\x89PNG\r\n\x1a\n"),
                'image/jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
                'image/vnd.radiance' => str_starts_with($head, '#?RADIANCE') || str_starts_with($head, '#?RGBE'),
                default => false,
            };

            return $ok ? [] : [['/media_type', 'file không đúng định dạng '.$type]];
        }

        try {
            $gltf = self::glb($file)['json'];
        } catch (RuntimeException $e) {
            return [['/path', $e->getMessage()]];
        }

        $found = [];

        if (($gltf['asset']['version'] ?? null) !== '2.0') {
            $found[] = ['/path', 'glTF phiên bản '.json_encode($gltf['asset']['version'] ?? null).', bộ đọc chỉ đọc 2.0'];
        }

        foreach ((array) ($gltf['extensionsRequired'] ?? []) as $extension) {
            if (! in_array($extension, self::EXTENSIONS, true)) {
                $found[] = ['/path', 'file bắt buộc phần mở rộng '.$extension.', bộ đọc của runtime không có'];
            }
        }

        foreach ((array) ($gltf['buffers'] ?? []) as $index => $buffer) {
            if (isset($buffer['uri'])) {
                $found[] = ['/path', 'buffer '.$index.' nằm ngoài file (uri) — tài nguyên phải là một file GLB'];
            }
        }

        foreach ((array) ($gltf['images'] ?? []) as $index => $image) {
            if (isset($image['uri']) || ! in_array($image['mimeType'] ?? null, ['image/png', 'image/jpeg'], true)) {
                $found[] = ['/path', 'ảnh '.$index.' không phải PNG/JPEG nằm trong file'];
            }
        }

        foreach ((array) ($gltf['meshes'] ?? []) as $index => $mesh) {
            foreach ((array) ($mesh['primitives'] ?? []) as $primitive) {
                if ((int) ($primitive['mode'] ?? 4) !== 4) {
                    $found[] = ['/path', 'mesh '.$index.' có primitive không phải tam giác (mode '.(int) $primitive['mode'].')'];
                }
            }
        }

        $names = array_map(static fn (mixed $node): string => is_array($node) ? (string) ($node['name'] ?? '') : '', (array) ($gltf['nodes'] ?? []));
        $bounds = self::bounds($gltf);

        if (is_array($record['bounds'] ?? null)) {
            if ($bounds === null) {
                $found[] = ['/bounds', 'file không có mesh để đo khung bao'];
            } else {
                foreach (['min', 'max'] as $end) {
                    for ($axis = 0; $axis < 3; $axis++) {
                        if (abs((float) $record['bounds'][$end][$axis] - $bounds[$end][$axis]) > self::BOUNDS_TOLERANCE) {
                            $found[] = ['/bounds/'.$end.'/'.$axis, 'khung bao ghi '.$record['bounds'][$end][$axis].', đo trên file '.round($bounds[$end][$axis], 6)];
                        }
                    }
                }

                for ($axis = 0; $axis < 3; $axis++) {
                    if (is_array($record['nominal_size_m'] ?? null) && abs((float) $record['nominal_size_m'][$axis] - ($bounds['max'][$axis] - $bounds['min'][$axis])) > 2 * self::BOUNDS_TOLERANCE) {
                        $found[] = ['/nominal_size_m/'.$axis, 'kích thước chuẩn ghi '.$record['nominal_size_m'][$axis].', đo trên file '.round($bounds['max'][$axis] - $bounds['min'][$axis], 6)];
                    }
                }
            }
        }

        if (is_array($record['rig'] ?? null)) {
            $joints = [];

            foreach ((array) ($gltf['skins'] ?? []) as $skin) {
                foreach ((array) ($skin['joints'] ?? []) as $joint) {
                    $joints[(int) $joint] = true;
                }
            }

            if ($joints === []) {
                $found[] = ['/rig', 'file không có skin (khung xương) cho nhân vật'];
            } elseif (count($joints) !== (int) $record['rig']['bones']) {
                $found[] = ['/rig/bones', 'ghi '.(int) $record['rig']['bones'].' xương, skin của file có '.count($joints)];
            }

            foreach (['root_bone' => $record['rig']['root_bone'] ?? null, ...array_combine(array_map(static fn (string $key): string => 'bone_map/'.$key, array_keys((array) ($record['rig']['bone_map'] ?? []))), array_values((array) ($record['rig']['bone_map'] ?? [])))] as $key => $bone) {
                if (! in_array((string) $bone, $names, true)) {
                    $found[] = ['/rig/'.$key, 'xương '.$bone.' không có trong file'];
                }
            }
        }

        $clips = [];

        foreach ((array) ($gltf['animations'] ?? []) as $animation) {
            $seconds = 0.0;

            foreach ((array) ($animation['samplers'] ?? []) as $sampler) {
                if (($sampler['interpolation'] ?? 'LINEAR') === 'CUBICSPLINE') {
                    $found[] = ['/clips', 'clip '.($animation['name'] ?? '?').' dùng nội suy CUBICSPLINE, bộ đọc của runtime không có'];
                }

                $seconds = max($seconds, (float) ($gltf['accessors'][(int) ($sampler['input'] ?? -1)]['max'][0] ?? 0));
            }

            $clips[(string) ($animation['name'] ?? '')] = (int) round($seconds * 1000);
        }

        foreach ((array) ($record['clips'] ?? []) as $index => $clip) {
            $name = (string) ($clip['name'] ?? '');

            if (! array_key_exists($name, $clips)) {
                $found[] = ['/clips/'.$index.'/name', 'file không có clip '.$name];
            } elseif (abs($clips[$name] - (int) $clip['duration_ms']) > self::CLIP_TOLERANCE_MS) {
                $found[] = ['/clips/'.$index.'/duration_ms', 'clip '.$name.' ghi '.(int) $clip['duration_ms'].' ms, trên file '.$clips[$name].' ms'];
            }
        }

        foreach ((array) ($record['joints'] ?? []) as $index => $joint) {
            if (! in_array((string) ($joint['node'] ?? ''), $names, true)) {
                $found[] = ['/joints/'.$index.'/node', 'khớp '.($joint['name'] ?? '?').' gắn vào node '.($joint['node'] ?? '?').', không có trong file'];
            }
        }

        foreach ((array) ($record['points'] ?? []) as $index => $point) {
            if (is_string($point['node'] ?? null) && ! in_array($point['node'], $names, true)) {
                $found[] = ['/points/'.$index.'/node', 'Moving point node is missing: '.$point['node']];
            }
            if (is_string($point['bone'] ?? null) && ! in_array($point['bone'], $names, true)) {
                $found[] = ['/points/'.$index.'/bone', 'điểm '.($point['name'] ?? '?').' gắn vào xương '.$point['bone'].', không có trong file'];
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $binding
     * @param  array<string, string>  $kinds  asset id → kind
     * @param  bool  $inSet  whether the binding is one of a set of the catalogue, which holds for every project: it may not name one object or one person by id
     * @return ?string why the binding cannot be given, in Vietnamese: a target that is not a component type of the environment catalogue or a prop of the prop catalogue, an id of one project in a set, an asset not in the store or of a kind the target does not take
     */
    private static function bindingProblem(array $binding, array $kinds, bool $inSet = false): ?string
    {
        $target = (string) ($binding['target'] ?? '');
        $asset = (string) ($binding['asset'] ?? '');

        if (preg_match('/^(component:[a-z_]+|object:(FLOOR|WALL_[SENW]|[A-Z]{2}[0-9]{2,3})|prop:[a-z][a-z0-9_]{0,63}|character:(\*|CH[0-9]{2}|[a-z][a-z0-9_]{0,31}))$/', $target) !== 1) {
            return 'đích '.json_encode($target).' không phải component:<loại>, object:<mã>, prop:<mã đạo cụ> hay character:<*|CHnn|vai>.';
        }

        [$kind, $name] = explode(':', $target, 2);

        if ($kind === 'component' && ! array_key_exists($name, (array) (Moto3DEnvironmentCatalog::document()['components'] ?? []))) {
            return 'đích '.$target.' không phải loại thành phần của thư viện bối cảnh 3D.';
        }

        if ($kind === 'prop' && Moto3DPropCatalog::prop($name) === null) {
            return 'đích '.$target.' không phải đạo cụ của thư viện đạo cụ 3D ('.Moto3DPropCatalog::FILE.').';
        }

        if ($inSet && ($kind === 'object' || preg_match('/^character:CH[0-9]{2}$/', $target) === 1)) {
            return 'bộ của kho dùng cho mọi dự án, không gán theo mã '.$target.' của một dự án — gán theo mã trong cấu hình của chủ đề.';
        }

        if (! isset($kinds[$asset])) {
            return 'tài nguyên '.json_encode($asset).' không có trong kho.';
        }

        $allowed = self::TARGET_KINDS[$kind];

        return in_array($kinds[$asset], $allowed, true) ? null : 'tài nguyên '.$asset.' loại '.$kinds[$asset].' không gán được cho '.$target.' (nhận '.implode(', ', $allowed).').';
    }

    /**
     * @param  array<string, mixed>  $pins
     * @return list<string> the violations of the pins against $defs/pins of the released schema
     */
    private static function pinsSchemaErrors(array $pins): array
    {
        $validator = new Validator;
        $validator->setMaxErrors(20);
        $validator->resolver()->registerRaw((string) file_get_contents(base_path(self::SCHEMA_FILE)), self::SCHEMA_ID);
        $result = $validator->validate(json_decode(Moto3DStructure::encode($pins)), Uri::parse(self::SCHEMA_ID.'#/$defs/pins', true));

        if ($result->isValid()) {
            return [];
        }

        $errors = [];

        foreach ((new ErrorFormatter)->format($result->error(), true) as $pointer => $messages) {
            foreach ((array) $messages as $message) {
                $errors[] = ($pointer === '' ? '(gốc)' : (string) $pointer).': '.$message;
            }
        }

        return $errors;
    }

    /** @return ?string the absolute file of a path of a record, null for a path that leaves the root */
    private static function absolute(string $path): ?string
    {
        if ($path === '' || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1 || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return null;
        }

        return self::rootDirectory().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<float> the column-major local matrix of a glTF node
     */
    private static function matrix(array $node): array
    {
        if (is_array($node['matrix'] ?? null) && count($node['matrix']) === 16) {
            return array_map('floatval', $node['matrix']);
        }

        [$tx, $ty, $tz] = array_map('floatval', (array) ($node['translation'] ?? [0, 0, 0]));
        [$x, $y, $z, $w] = array_map('floatval', (array) ($node['rotation'] ?? [0, 0, 0, 1]));
        [$sx, $sy, $sz] = array_map('floatval', (array) ($node['scale'] ?? [1, 1, 1]));

        return [
            (1 - 2 * ($y * $y + $z * $z)) * $sx, 2 * ($x * $y + $w * $z) * $sx, 2 * ($x * $z - $w * $y) * $sx, 0.0,
            2 * ($x * $y - $w * $z) * $sy, (1 - 2 * ($x * $x + $z * $z)) * $sy, 2 * ($y * $z + $w * $x) * $sy, 0.0,
            2 * ($x * $z + $w * $y) * $sz, 2 * ($y * $z - $w * $x) * $sz, (1 - 2 * ($x * $x + $y * $y)) * $sz, 0.0,
            $tx, $ty, $tz, 1.0,
        ];
    }

    /** @return list<float> */
    private static function identity(): array
    {
        return [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0];
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @return list<float> a × b, column-major
     */
    private static function multiply(array $a, array $b): array
    {
        $out = array_fill(0, 16, 0.0);

        for ($column = 0; $column < 4; $column++) {
            for ($row = 0; $row < 4; $row++) {
                for ($k = 0; $k < 4; $k++) {
                    $out[$column * 4 + $row] += $a[$k * 4 + $row] * $b[$column * 4 + $k];
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<float>  $m
     * @param  list<float|int>  $p
     * @return array{0: float, 1: float, 2: float}
     */
    private static function transform(array $m, array $p): array
    {
        return [
            $m[0] * $p[0] + $m[4] * $p[1] + $m[8] * $p[2] + $m[12],
            $m[1] * $p[0] + $m[5] * $p[1] + $m[9] * $p[2] + $m[13],
            $m[2] * $p[0] + $m[6] * $p[1] + $m[10] * $p[2] + $m[14],
        ];
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} */
    private static function load(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $file = self::$file ?? self::FILE;
        $path = preg_match('#^([A-Za-z]:[\\\\/]|/)#', $file) === 1 ? $file : base_path($file);
        $content = @file_get_contents($path);

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Kho tài nguyên 3D ('.$file.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Kho tài nguyên 3D ('.$file.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
