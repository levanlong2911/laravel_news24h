<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use JsonException;
use RuntimeException;

final class Moto3DPartGeometryBindings
{
    /** @var string the catalog of the part geometry bindings, relative to the base path; 1.0.0 (straight_tube only) stays as the history of the builds that pinned it */
    public const FILE = 'resources/ai/moto/3d/Moto3DPartGeometryBindings-1.1.0.json';

    /** @var string the format the catalog declares */
    public const FORMAT = 'moto-3d-part-geometry-bindings-v1';

    /** @var string the version of the catalog this resolver reads: 1.1.0 adds crest_under_tube */
    public const VERSION = '1.1.0';

    /** @var list<string> the units a diameter source may be given in */
    public const UNITS = ['mm'];

    /** @var list<string> the fields every entry carries, each a non-empty string */
    private const TEXT_FIELDS = ['id', 'project_id', 'design_stage_id', 'design_sha256', 'part_id', 'expected_kind', 'profile'];

    /** @var array<string, list<string>> the fields an entry of a profile carries besides TEXT_FIELDS, each a non-empty string: straight_tube its two anchors (and a diameter_source), crest_under_tube the straight_tube binding of the tube its crest runs under (and the relation of the design it reads) */
    private const PROFILE_FIELDS = ['straight_tube' => ['start_anchor', 'end_anchor'], 'crest_under_tube' => ['tube_binding']];

    /** @var list<string> the fields of the relation of a crest_under_tube entry, each a non-empty string */
    private const RELATION_FIELDS = ['type', 'target'];

    /** @var list<string> the fields of the diameter source of an entry, each a non-empty string */
    private const DIAMETER_FIELDS = ['feature_id', 'measure_key', 'unit'];

    /** @var array<int, string> the axes of a vehicle-space position, by index */
    private const AXES = [0 => 'x', 1 => 'y', 2 => 'z'];

    /**
     * @param  ?string  $path  the absolute path of the catalog to read; null reads self::FILE under the base path
     */
    public function __construct(private readonly ?string $path = null) {}

    /**
     * @return array{format: string, version: string, file: string, sha256: string, resolver_sha256: string, entries: list<array<string, mixed>>} the catalog as the file holds it now
     *
     * @throws RuntimeException when the file cannot be read, is not UTF-8 with LF line ends and no BOM, is not valid JSON, has another format or version, an entry lacks a field, has one of another type, a profile its expected kind is not built by or a diameter unit the resolver does not take, whether or not a build uses that entry, or two entries bind the same project, design stage, design hash and part
     */
    public function catalog(): array
    {
        return self::read($this->path ?? base_path(self::FILE));
    }

    /**
     * @param  string  $path  the absolute path of the catalog
     * @return array{format: string, version: string, file: string, sha256: string, resolver_sha256: string, entries: list<array<string, mixed>>} the catalog, its hash taken over the raw bytes of the file
     *
     * @throws RuntimeException see catalog()
     */
    public static function read(string $path): array
    {
        $file = basename($path);
        $bytes = is_file($path) ? file_get_contents($path) : false;

        if ($bytes === false) {
            throw self::invalid($file, 'không đọc được file.');
        }

        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            throw self::invalid($file, 'file có BOM; danh mục phải là UTF-8 không BOM.');
        }

        if (str_contains($bytes, "\r")) {
            throw self::invalid($file, 'file có ký tự CR; danh mục chỉ xuống dòng bằng LF.');
        }

        if (! mb_check_encoding($bytes, 'UTF-8')) {
            throw self::invalid($file, 'file không phải UTF-8.');
        }

        try {
            $document = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw self::invalid($file, 'JSON lỗi: '.$exception->getMessage().'.');
        }

        if (! is_array($document) || array_is_list($document)) {
            throw self::invalid($file, 'gốc của danh mục phải là object.');
        }

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw self::invalid($file, 'format phải là '.self::FORMAT.', đang là '.json_encode($document['format'] ?? null).'.');
        }

        if (($document['version'] ?? null) !== self::VERSION) {
            throw self::invalid($file, 'version phải là '.self::VERSION.', đang là '.json_encode($document['version'] ?? null).'.');
        }

        $entries = $document['entries'] ?? null;

        if (! is_array($entries) || ! array_is_list($entries)) {
            throw self::invalid($file, 'entries phải là một danh sách.');
        }

        $seen = [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                throw self::invalid($file, "entries[{$index}] phải là object.");
            }

            foreach (self::TEXT_FIELDS as $field) {
                if (! is_string($entry[$field] ?? null) || trim($entry[$field]) === '') {
                    throw self::invalid($file, "entries[{$index}].{$field} thiếu hoặc không phải chuỗi khác rỗng.");
                }
            }

            if (! in_array($entry['profile'], Moto3DProceduralTemplates::profilesOf($entry['expected_kind']), true) || ! isset(self::PROFILE_FIELDS[$entry['profile']])) {
                throw self::invalid($file, "entries[{$index}] ({$entry['id']}).profile: profile {$entry['profile']} chưa được hỗ trợ cho loại {$entry['expected_kind']}.");
            }

            foreach (self::PROFILE_FIELDS[$entry['profile']] as $field) {
                if (! is_string($entry[$field] ?? null) || trim($entry[$field]) === '') {
                    throw self::invalid($file, "entries[{$index}].{$field} thiếu hoặc không phải chuỗi khác rỗng.");
                }
            }

            if ($entry['profile'] === 'straight_tube') {
                $diameter = $entry['diameter_source'] ?? null;

                if (! is_array($diameter) || array_is_list($diameter)) {
                    throw self::invalid($file, "entries[{$index}].diameter_source thiếu hoặc không phải object.");
                }

                foreach (self::DIAMETER_FIELDS as $field) {
                    if (! is_string($diameter[$field] ?? null) || trim($diameter[$field]) === '') {
                        throw self::invalid($file, "entries[{$index}].diameter_source.{$field} thiếu hoặc không phải chuỗi khác rỗng.");
                    }
                }

                if (! in_array($diameter['unit'], self::UNITS, true)) {
                    throw self::invalid($file, "entries[{$index}] ({$entry['id']}).diameter_source.unit: đơn vị {$diameter['unit']} không được hỗ trợ (chỉ ".implode(', ', self::UNITS).').');
                }
            }

            if ($entry['profile'] === 'crest_under_tube') {
                $relation = $entry['relation'] ?? null;

                if (! is_array($relation) || array_is_list($relation)) {
                    throw self::invalid($file, "entries[{$index}] ({$entry['id']}).relation thiếu hoặc không phải object.");
                }

                foreach (self::RELATION_FIELDS as $field) {
                    if (! is_string($relation[$field] ?? null) || trim($relation[$field]) === '') {
                        throw self::invalid($file, "entries[{$index}] ({$entry['id']}).relation.{$field} thiếu hoặc không phải chuỗi khác rỗng.");
                    }
                }

                $tube = array_values(array_filter($entries, static fn (mixed $other): bool => is_array($other) && ($other['id'] ?? null) === $entry['tube_binding']))[0] ?? null;

                if (! is_array($tube) || ($tube['profile'] ?? null) !== 'straight_tube' || ($tube['part_id'] ?? null) !== $relation['target'] || ($tube['project_id'] ?? null) !== $entry['project_id'] || ($tube['design_stage_id'] ?? null) !== $entry['design_stage_id'] || ($tube['design_sha256'] ?? null) !== $entry['design_sha256']) {
                    throw self::invalid($file, "entries[{$index}] ({$entry['id']}).tube_binding: {$entry['tube_binding']} phải là một binding straight_tube của part {$relation['target']} cùng project, design stage và design hash.");
                }
            }

            $key = implode('|', [$entry['project_id'], $entry['design_stage_id'], $entry['design_sha256'], $entry['part_id']]);

            if (isset($seen[$key])) {
                throw self::invalid($file, "entries[{$index}] ({$entry['id']}) trùng binding entries[{$seen[$key]}] ({$entries[$seen[$key]]['id']}) cho cùng project, design stage, design hash và part {$entry['part_id']}.");
            }

            $seen[$key] = $index;
        }

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'file' => $file,
            'sha256' => 'sha256:'.hash('sha256', $bytes),
            'resolver_sha256' => self::resolverHash(),
            'entries' => $entries,
        ];
    }

    /**
     * @return string the hash of the code of this resolver
     */
    public static function resolverHash(): string
    {
        return 'sha256:'.hash_file('sha256', __FILE__);
    }

    /**
     * @param  array<string, mixed>  $catalog  the catalog read()
     * @param  array<string, mixed>  $document  the document of the draft: its project_id and its sources, where sources[kind=design] pins the design
     * @param  array<string, mixed>  $row  the present part of the draft the binding is for
     * @param  array<string, mixed>  $design  the approved design the draft was built from
     * @return ?array<string, mixed> the binding of the part, checked against the design it pins: straight_tube {binding_id, profile, part_id, design_stage_id, design_sha256, start_anchor, end_anchor, diameter{feature_id, measure_key, value, unit, basis}}, crest_under_tube as crest() gives it; null when the catalog binds nothing to the part of this project
     *
     * @throws RuntimeException naming the part, the binding and the field when a binding of the part pins another design stage or hash, or the part, its kind, the profile, an anchor, a coordinate, the feature, the measure, its value, its unit, the relation or the tube does not answer it
     */
    public static function resolve(array $catalog, array $document, array $row, array $design): ?array
    {
        $partId = (string) $row['part_id'];
        $projectId = (string) $document['project_id'];
        $own = array_values(array_filter($catalog['entries'], static fn (array $entry): bool => $entry['project_id'] === $projectId && $entry['part_id'] === $partId));

        if ($own === []) {
            return null;
        }

        $designSource = null;

        foreach ((array) ($document['sources'] ?? []) as $source) {
            if (is_array($source) && ($source['kind'] ?? null) === 'design') {
                $designSource = $source;

                break;
            }
        }

        $ids = implode(', ', array_column($own, 'id'));

        if (! is_string($designSource['id'] ?? null) || ! is_string($designSource['sha256'] ?? null)) {
            throw new RuntimeException("Part {$partId} · binding {$ids} · design_stage_id: draft không ghim nguồn thiết kế (sources[kind=design]) nên không đối chiếu được binding.");
        }

        $matching = array_values(array_filter($own, static fn (array $entry): bool => $entry['design_stage_id'] === $designSource['id'] && $entry['design_sha256'] === $designSource['sha256']));

        if ($matching === []) {
            throw new RuntimeException("Part {$partId} · binding {$ids} · design_sha256: binding không khớp nguồn thiết kế hiện hành — binding ghim {$own[0]['design_stage_id']} / {$own[0]['design_sha256']}, nguồn hiện hành là {$designSource['id']} / {$designSource['sha256']}.");
        }

        $entry = $matching[0];
        $at = "Part {$partId} · binding {$entry['id']}";
        $part = null;

        foreach ((array) ($design['parts'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $partId) {
                $part = $candidate;

                break;
            }
        }

        if ($part === null) {
            throw new RuntimeException("{$at} · part_id: thiết kế không có part {$partId}.");
        }

        if ($row['kind'] !== $entry['expected_kind'] || ($part['kind'] ?? null) !== $entry['expected_kind']) {
            throw new RuntimeException("{$at} · expected_kind: part là loại ".json_encode($part['kind'] ?? null).", binding khai {$entry['expected_kind']}.");
        }

        if (! in_array($entry['profile'], Moto3DProceduralTemplates::profilesOf($entry['expected_kind']), true)) {
            throw new RuntimeException("{$at} · profile: profile {$entry['profile']} chưa được hỗ trợ cho loại {$entry['expected_kind']}.");
        }

        if ($entry['profile'] === 'crest_under_tube') {
            return self::crest($catalog, $document, $row, $design, $entry, $part, $at, $designSource);
        }

        $anchors = [];

        foreach ((array) ($row['anchors'] ?? []) as $anchor) {
            if (is_array($anchor) && is_string($anchor['id'] ?? null)) {
                $anchors[$anchor['id']] = $anchor;
            }
        }

        foreach (['start_anchor', 'end_anchor'] as $role) {
            $name = $entry[$role];
            $anchor = $anchors[$name] ?? throw new RuntimeException("{$at} · {$role}: part không có anchor {$name} (design parts[{$partId}].points.{$name}).");
            $position = $anchor['position'] ?? null;

            foreach (self::AXES as $index => $axis) {
                $value = is_array($position) ? ($position[$index] ?? null) : null;

                if ($value === null) {
                    throw new RuntimeException("{$at} · {$role}: anchor {$name} thiếu tọa độ trục {$axis}.");
                }

                if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
                    throw new RuntimeException("{$at} · {$role}: tọa độ trục {$axis} của anchor {$name} không phải số hữu hạn.");
                }
            }
        }

        $diameter = $entry['diameter_source'];
        $feature = null;

        foreach ((array) ($design['features'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $diameter['feature_id']) {
                $feature = $candidate;

                break;
            }
        }

        if ($feature === null) {
            throw new RuntimeException("{$at} · diameter_source.feature_id: thiết kế không có feature {$diameter['feature_id']}.");
        }

        if (! in_array($partId, (array) ($feature['parts'] ?? []), true)) {
            throw new RuntimeException("{$at} · diameter_source.feature_id: feature {$diameter['feature_id']} không tham chiếu part {$partId}.");
        }

        $path = "{$diameter['feature_id']}.measures.{$diameter['measure_key']}";
        $measure = ((array) ($feature['measures'] ?? []))[$diameter['measure_key']] ?? null;

        if (! is_array($measure)) {
            throw new RuntimeException("{$at} · diameter_source.measure_key: thiết kế không có số đo {$path}.");
        }

        $value = $measure['value'] ?? null;

        if (! is_int($value) && ! is_float($value)) {
            throw new RuntimeException("{$at} · diameter_source: {$path}.value phải là số, đang là ".get_debug_type($value).'.');
        }

        if (! is_finite((float) $value) || $value <= 0) {
            throw new RuntimeException("{$at} · diameter_source: {$path}.value phải là số hữu hạn lớn hơn 0, đang là {$value}.");
        }

        if (! in_array($diameter['unit'], self::UNITS, true)) {
            throw new RuntimeException("{$at} · diameter_source.unit: đơn vị {$diameter['unit']} không được hỗ trợ (chỉ ".implode(', ', self::UNITS).').');
        }

        if (($measure['unit'] ?? null) !== $diameter['unit']) {
            throw new RuntimeException("{$at} · diameter_source.unit: {$path}.unit là ".json_encode($measure['unit'] ?? null).", binding khai {$diameter['unit']}.");
        }

        return [
            'binding_id' => $entry['id'],
            'profile' => $entry['profile'],
            'part_id' => $partId,
            'design_stage_id' => $designSource['id'],
            'design_sha256' => $designSource['sha256'],
            'start_anchor' => $entry['start_anchor'],
            'end_anchor' => $entry['end_anchor'],
            'diameter' => [
                'feature_id' => $diameter['feature_id'],
                'measure_key' => $diameter['measure_key'],
                'value' => $value,
                'unit' => $diameter['unit'],
                'basis' => $measure['basis'] ?? null,
            ],
        ];
    }

    /**
     * A crest_under_tube binding: the design part reads the relation the entry names (relations[] of the part: its type and
     * target), the tube is the straight_tube binding the entry names, resolved on the part of the draft it binds, and its
     * two anchors and radius are given in the frame of the bound part (metres, from the transform of the part, the frame
     * Moto3DProceduralTemplates builds in).
     *
     * @param  array<string, mixed>  $catalog  the catalog read()
     * @param  array<string, mixed>  $document  the document of the draft: its parts hold the row of the tube
     * @param  array<string, mixed>  $row  the present part of the draft the binding is for, its transform the frame of the result
     * @param  array<string, mixed>  $design  the approved design the draft was built from
     * @param  array<string, mixed>  $entry  the crest_under_tube entry of the part
     * @param  array<string, mixed>  $part  the part of the design the entry binds
     * @param  string  $at  the part and binding the errors name
     * @param  array<string, mixed>  $designSource  the design the draft pins (sources[kind=design])
     * @return array{binding_id: string, profile: string, part_id: string, design_stage_id: string, design_sha256: string, relation: array{type: string, target: string, note: ?string}, tube: array{binding_id: string, part_id: string, start_anchor: string, end_anchor: string, start: list<float>, end: list<float>, radius_m: float, diameter: array<string, mixed>}}
     *
     * @throws RuntimeException naming the part, the binding and the field when the design lacks the relation or the tube does not resolve
     */
    private static function crest(array $catalog, array $document, array $row, array $design, array $entry, array $part, string $at, array $designSource): array
    {
        $relation = null;

        foreach ((array) ($part['relations'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['type'] ?? null) === $entry['relation']['type'] && ($candidate['target'] ?? null) === $entry['relation']['target']) {
                $relation = $candidate;

                break;
            }
        }

        if ($relation === null) {
            throw new RuntimeException("{$at} · relation: thiết kế part {$row['part_id']} không có quan hệ {$entry['relation']['type']} → {$entry['relation']['target']} mà binding đọc.");
        }

        $tubeRow = null;

        foreach ((array) ($document['parts'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['part_id'] ?? null) === $entry['relation']['target']) {
                $tubeRow = $candidate;

                break;
            }
        }

        if ($tubeRow === null || ($tubeRow['present'] ?? false) !== true) {
            throw new RuntimeException("{$at} · tube_binding: draft không có part {$entry['relation']['target']} đang có mặt để đỡ ống.");
        }

        $tube = self::resolve(['entries' => array_values(array_filter($catalog['entries'], static fn (array $other): bool => $other['id'] === $entry['tube_binding']))] + $catalog, $document, $tubeRow, $design);

        if ($tube === null || $tube['profile'] !== 'straight_tube') {
            throw new RuntimeException("{$at} · tube_binding: {$entry['tube_binding']} không giải được thành ống thẳng của part {$entry['relation']['target']}.");
        }

        $origin = array_map('floatval', (array) $row['transform']['position']);
        $positions = array_column(array_values(array_filter((array) $tubeRow['anchors'], 'is_array')), 'position', 'id');
        $local = static fn (array $position): array => array_map(static fn (float|int $value, float $centre): float => (float) $value - $centre, $position, $origin);

        return [
            'binding_id' => $entry['id'],
            'profile' => $entry['profile'],
            'part_id' => (string) $row['part_id'],
            'design_stage_id' => $designSource['id'],
            'design_sha256' => $designSource['sha256'],
            'relation' => ['type' => (string) $relation['type'], 'target' => (string) $relation['target'], 'note' => is_string($relation['note'] ?? null) ? $relation['note'] : null],
            'tube' => [
                'binding_id' => $tube['binding_id'],
                'part_id' => $tube['part_id'],
                'start_anchor' => $tube['start_anchor'],
                'end_anchor' => $tube['end_anchor'],
                'start' => $local((array) $positions[$tube['start_anchor']]),
                'end' => $local((array) $positions[$tube['end_anchor']]),
                'radius_m' => $tube['diameter']['value'] / 2000,
                'diameter' => $tube['diameter'],
            ],
        ];
    }

    /**
     * @param  string  $file  the name of the catalog file
     * @param  string  $problem  what is wrong with it
     * @return RuntimeException the configuration error of the builder
     */
    private static function invalid(string $file, string $problem): RuntimeException
    {
        return new RuntimeException("Cấu hình bộ dựng 3D lỗi — danh mục binding hình học ({$file}): {$problem}");
    }
}
