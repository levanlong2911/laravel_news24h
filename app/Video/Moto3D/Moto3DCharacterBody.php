<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/**
 * The body and the height of each person of a shot, read from the description of that person in the approved script by
 * the released rules (Moto3DCharacterBodyRules-1.0.0.json, format moto-3d-character-body-rules-v1). Only the sex word the
 * description opens with and a height written as an attribute of its own are read, each with its evidence (pointer and
 * quoted span); nothing else of the prose. A stated sex gives the body bound to its role in the asset set; no stated sex
 * gives the default body of the configuration; an ambiguity is undetermined, never guessed, and takes the default of its
 * field. A height not read leaves the person at the default height of the runtime.
 */
final class Moto3DCharacterBody
{
    public const FILE = 'resources/ai/moto/3d/Moto3DCharacterBodyRules-1.0.0.json';

    public const FORMAT = 'moto-3d-character-body-rules-v1';

    /** @var string the configuration key of the asset a person whose description states no sex is drawn with */
    public const DEFAULT_BODY_CONFIG = 'video.moto3d.character_default_body';

    /** @var list<string> what the rules say of a field */
    public const STATUSES = ['stated', 'not_stated', 'undetermined'];

    /** @var list<string> the reasons a field is not stated */
    public const NOT_STATED = ['no_description', 'person', 'other_word', 'no_height'];

    /** @var list<string> the reasons a field is undetermined */
    public const UNDETERMINED = ['several_sexes', 'joined_word', 'range', 'several_heights', 'not_own_attribute', 'out_of_range'];

    /** @var ?array{json: string, document: array<string, mixed>, sha256: string} */
    private static ?array $loaded = null;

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

    /** @return array{version: string, sha256: string} */
    public static function pin(): array
    {
        return ['version' => self::version(), 'sha256' => self::sha256()];
    }

    /**
     * The sex a description opens with.
     *
     * @param  ?string  $pointer  the JSON pointer of the description in the approved script
     * @param  ?array<string, mixed>  $document  rules to read with (tests); the released file when left out
     * @return array{status: string, value: ?string, reason: ?string, pointer: ?string, span: ?string} value female or male when stated; span the opening word as written
     */
    public static function sex(string $text, ?string $pointer, ?array $document = null): array
    {
        $rules = (array) (($document ?? self::document())['sex'] ?? []);

        if (trim($text) === '') {
            return self::field('not_stated', null, 'no_description', $pointer, null);
        }

        if (preg_match(self::regex((string) $rules['leading_word']), $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return self::field('not_stated', null, 'other_word', $pointer, null);
        }

        $word = (string) $match[1][0];
        $key = strtolower($word);
        $after = substr($text, (int) $match[1][1] + strlen($word));
        $words = array_change_key_case((array) $rules['words'], CASE_LOWER);
        $none = array_map('strtolower', (array) $rules['no_sex_words']);

        if (! isset($words[$key]) && ! in_array($key, $none, true)) {
            return self::field('not_stated', null, 'other_word', $pointer, $word);
        }

        if (preg_match(self::regex((string) $rules['word_end']), $after) !== 1) {
            return preg_match(self::regex((string) $rules['joined']), $after) === 1
                ? self::field('undetermined', null, 'joined_word', $pointer, $word)
                : self::field('not_stated', null, 'other_word', $pointer, $word);
        }

        if (preg_match(self::regex((string) $rules['several']), $after, $next) === 1 && (isset($words[strtolower($next[1])]) || in_array(strtolower($next[1]), $none, true))) {
            return self::field('undetermined', null, 'several_sexes', $pointer, trim(substr($text, (int) $match[1][1], strlen($word) + strlen($next[0]))));
        }

        return isset($words[$key])
            ? self::field('stated', (string) $words[$key], null, $pointer, $word)
            : self::field('not_stated', null, 'person', $pointer, $word);
    }

    /**
     * The height a description gives as an attribute of its own.
     *
     * @param  ?string  $pointer  the JSON pointer of the description in the approved script
     * @param  ?array<string, mixed>  $document  rules to read with (tests); the released file when left out
     * @return array{status: string, value: ?float, reason: ?string, pointer: ?string, span: ?string} value in metres when stated; span the attribute as written
     */
    public static function height(string $text, ?string $pointer, ?array $document = null): array
    {
        $rules = (array) (($document ?? self::document())['height'] ?? []);

        if (trim($text) === '') {
            return self::field('not_stated', null, 'no_description', $pointer, null);
        }

        $found = [];

        foreach ((array) $rules['measures'] as $measure) {
            preg_match_all(self::regex((string) $measure['pattern']), $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($matches as $match) {
                $found[] = ['at' => (int) $match[0][1], 'end' => (int) $match[0][1] + strlen((string) $match[0][0]), 'metres' => round((float) $match[1][0] * (float) $measure['metres_per_unit'], 3)];
            }
        }

        if ($found === []) {
            return self::field('not_stated', null, 'no_height', $pointer, null);
        }

        usort($found, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $qualifiers = array_map('strtolower', (array) $rules['qualifiers']);
        $own = [];

        foreach ($found as $measure) {
            [$from, $to] = self::attribute($text, $measure['at'], $measure['end'], (string) $rules['breaks']);
            $span = trim(substr($text, $from, $to - $from));

            if (preg_match(self::regex((string) $rules['range_before']), substr($text, 0, $measure['at'])) === 1 || preg_match(self::regex((string) $rules['range_after']), substr($text, $measure['end'])) === 1) {
                return self::field('undetermined', null, 'range', $pointer, $span);
            }

            $rest = trim(substr($text, $from, $measure['at'] - $from).' '.substr($text, $measure['end'], $to - $measure['end']));
            $words = $rest === '' ? [] : preg_split('/\s+/u', strtolower($rest));

            if (array_diff($words, $qualifiers) === []) {
                $own[] = $measure + ['span' => $span];
            }
        }

        if ($own === []) {
            $first = $found[0];
            [$from, $to] = self::attribute($text, $first['at'], $first['end'], (string) $rules['breaks']);

            return self::field('undetermined', null, 'not_own_attribute', $pointer, trim(substr($text, $from, $to - $from)));
        }

        if (count(array_unique(array_map(static fn (array $row): string => number_format($row['metres'], 3, '.', ''), $own))) > 1) {
            return self::field('undetermined', null, 'several_heights', $pointer, implode(' | ', array_column($own, 'span')));
        }

        $height = $own[0]['metres'];

        if ($height < (float) $rules['min_m'] || $height > (float) $rules['max_m']) {
            return self::field('undetermined', null, 'out_of_range', $pointer, $own[0]['span']);
        }

        return self::field('stated', $height, null, $pointer, $own[0]['span']);
    }

    /**
     * Reads one character of the approved script.
     *
     * @param  array<string, mixed>  $character  {id, description, pointer?} a character of document.data.characters with the pointer of its description
     * @param  ?array<string, mixed>  $document  rules to read with (tests)
     * @return array{id: string, pointer: ?string, sex: array<string, mixed>, height: array<string, mixed>}
     */
    public static function read(array $character, ?array $document = null): array
    {
        $text = is_string($character['description'] ?? null) ? $character['description'] : '';
        $pointer = is_string($character['pointer'] ?? null) ? $character['pointer'] : null;

        return ['id' => (string) ($character['id'] ?? ''), 'pointer' => $pointer, 'sex' => self::sex($text, $pointer, $document), 'height' => self::height($text, $pointer, $document)];
    }

    /**
     * The body and the height every person of a plan is drawn at: the asset of the role of the stated sex in the bindings
     * of the asset set, the default asset for a person whose description states no sex (or is missing or undetermined),
     * the stated height or none (the default of the runtime).
     *
     * @param  ?list<array<string, mixed>>  $characters  the approved script characters of the shot (Video3DSourceService script_characters); null when the script was not read: no person is cast
     * @param  list<string>  $people  the persons of the plan, CHnn, in its order
     * @param  list<array{target: string, asset: string}>  $bindings  the bindings of the asset set (Moto3DAssetCatalog::set()['bindings'])
     * @param  string  $defaultAsset  the asset of a person whose sex is not read (DEFAULT_BODY_CONFIG)
     * @param  ?array<string, mixed>  $document  rules to read with (tests)
     * @return list<array{id: string, asset: string, role: string, body: ?string, height_m: ?float, sex: array<string, mixed>, height: array<string, mixed>}>
     *
     * @throws RuntimeException in Vietnamese when the set binds no asset to the role of a body, or the default asset to none
     */
    public static function cast(?array $characters, array $people, array $bindings, string $defaultAsset, ?array $document = null): array
    {
        if ($characters === null) {
            return [];
        }

        $doc = $document ?? self::document();
        $roles = [];

        foreach ($bindings as $binding) {
            if (is_array($binding) && preg_match('/^character:([a-z][a-z0-9_]{0,31})$/', (string) ($binding['target'] ?? ''), $match) === 1) {
                $roles[$match[1]] ??= (string) ($binding['asset'] ?? '');
            }
        }

        $byId = [];

        foreach ($characters as $character) {
            if (is_array($character) && is_string($character['id'] ?? null)) {
                $byId[$character['id']] ??= $character;
            }
        }

        $cast = [];

        foreach ($people as $id) {
            $read = isset($byId[$id]) ? self::read($byId[$id], $doc) : ['sex' => self::field('not_stated', null, 'no_description', null, null), 'height' => self::field('not_stated', null, 'no_description', null, null)];
            $body = $read['sex']['status'] === 'stated' ? (string) $read['sex']['value'] : null;

            if ($body !== null) {
                $role = (string) ($doc['bodies'][$body]['role'] ?? '');
                $asset = $roles[$role] ?? throw new RuntimeException('Bộ gán tài nguyên 3D không gán thân nào cho vai character:'.$role.' (giới tính '.$body.' của '.$id.').');
            } else {
                $role = array_search($defaultAsset, $roles, true);

                if ($role === false) {
                    throw new RuntimeException('Thân mặc định '.self::DEFAULT_BODY_CONFIG.' = '.json_encode($defaultAsset).' không phải tài nguyên bộ gán tài nguyên 3D gán cho vai thân nào.');
                }

                $asset = $defaultAsset;
            }

            $cast[] = ['id' => (string) $id, 'asset' => $asset, 'role' => (string) $role, 'body' => $body, 'height_m' => $read['height']['status'] === 'stated' ? (float) $read['height']['value'] : null, 'sex' => $read['sex'], 'height' => $read['height']];
        }

        return $cast;
    }

    /**
     * cast() of the persons of one shot as its sources give them: the approved script characters Video3DSourceService
     * read for it, the bindings of the asset set and the default body of the configuration.
     *
     * @param  array<string, mixed>  $sources  Video3DSourceService::forShot() (or one row of forExecutions()) of the shot
     * @param  string  $set  the asset set of Moto3DAssetCatalog the persons are drawn from
     * @return list<array<string, mixed>> cast(); empty when the sources carry no script characters (not read, or a source of before)
     *
     * @throws RuntimeException in Vietnamese as cast()
     */
    public static function castForShot(array $sources, string $set): array
    {
        $characters = is_array($sources['script_characters'] ?? null) ? $sources['script_characters'] : null;

        if ($characters === null || ! is_array($sources['shot'] ?? null)) {
            return [];
        }

        return self::cast($characters, Moto3DShotDraft::persons($sources['shot']), (array) (Moto3DAssetCatalog::set($set)['bindings'] ?? []), (string) config(self::DEFAULT_BODY_CONFIG));
    }

    /**
     * @param  list<array<string, mixed>>  $cast  cast()
     * @return array<string, string> the role of each person (CHnn → role) for the character:<role> bindings of the asset set
     */
    public static function roles(array $cast): array
    {
        return array_column($cast, 'role', 'id');
    }

    /**
     * The block of the persons an asset pin draws (Moto3DAssetCatalog pins `people`): the rules read with, the default body,
     * and each person's asset, height and the evidence of both.
     *
     * @param  list<array<string, mixed>>  $cast  cast()
     * @return ?array{rules: array{version: string, sha256: string}, default_body: string, characters: list<array<string, mixed>>} null for an empty cast
     */
    public static function people(array $cast, string $defaultAsset): ?array
    {
        if ($cast === []) {
            return null;
        }

        return [
            'rules' => self::pin(),
            'default_body' => $defaultAsset,
            'characters' => array_map(static fn (array $row): array => ['id' => $row['id'], 'asset' => $row['asset'], 'height_m' => $row['height_m'], 'sex' => $row['sex'], 'height' => $row['height']], $cast),
        ];
    }

    /**
     * What a plan of these persons assumes because a description does not state it: the default body of a person whose sex is
     * not read, the default height of a person whose height is not read, each with its pointer and reason.
     *
     * @param  list<array<string, mixed>>  $cast  cast()
     * @param  float  $defaultHeight  the height of a person the runtime draws when none is given, in metres
     * @return list<array{path: string, value: mixed, basis: string}> entries of the plan's assumptions
     */
    public static function assumptions(array $cast, float $defaultHeight): array
    {
        $reasons = (array) (self::document()['reasons'] ?? []);
        $where = static fn (string $id, array $field): string => $field['pointer'] === null
            ? 'Kịch bản đã duyệt không có mô tả '.$id
            : 'Mô tả '.$id.' trong kịch bản đã duyệt ('.$field['pointer'].($field['span'] === null ? '' : ', "'.$field['span'].'"').'): '.($reasons[$field['reason']] ?? $field['reason']);
        $out = [];

        foreach ($cast as $row) {
            if ($row['body'] === null) {
                $out[] = ['path' => 'initial_state.characters.'.$row['id'].'.body', 'value' => $row['asset'], 'basis' => $where($row['id'], $row['sex']).' — mô tả không nêu giới tính, dùng thân mặc định '.$row['asset'].' ('.self::DEFAULT_BODY_CONFIG.').'];
            }

            if ($row['height_m'] === null) {
                $out[] = ['path' => 'initial_state.characters.'.$row['id'].'.height_m', 'value' => $defaultHeight, 'basis' => $where($row['id'], $row['height']).' — dùng chiều cao mặc định '.$defaultHeight.' m của bộ dựng.'];
            }
        }

        return $out;
    }

    /**
     * Every problem of a rules document: format, version, the fields the reader needs, reasons for every reason code, and
     * every case read as it expects.
     *
     * @param  ?array<string, mixed>  $document  the released file when left out
     * @return list<string> in Vietnamese, empty when the rules hold
     */
    public static function problems(?array $document = null): array
    {
        $doc = $document ?? self::document();
        $problems = [];

        if (($doc['format'] ?? null) !== self::FORMAT) {
            $problems[] = 'format phải là '.self::FORMAT.'.';
        }

        if (! is_string($doc['version'] ?? null) || preg_match('/^\d+\.\d+\.\d+$/', $doc['version']) !== 1) {
            $problems[] = 'version phải là MAJOR.MINOR.PATCH.';
        }

        foreach (['sex' => ['leading_word', 'word_end', 'joined', 'several'], 'height' => ['range_before', 'range_after', 'breaks']] as $group => $keys) {
            foreach ($keys as $key) {
                if (! is_string($doc[$group][$key] ?? null) || @preg_match(self::regex((string) $doc[$group][$key]), '') === false) {
                    $problems[] = "{$group}.{$key} phải là một biểu thức chính quy đọc được.";
                }
            }
        }

        foreach ((array) ($doc['sex']['words'] ?? []) as $word => $body) {
            if (! is_string($doc['bodies'][$body]['role'] ?? null)) {
                $problems[] = "sex.words.{$word} chỉ tới thân {$body} không có trong bodies.";
            }
        }

        foreach ((array) ($doc['height']['measures'] ?? []) as $index => $measure) {
            if (! is_string($measure['pattern'] ?? null) || @preg_match(self::regex((string) $measure['pattern']), '') === false || ! is_numeric($measure['metres_per_unit'] ?? null)) {
                $problems[] = "height.measures[{$index}] cần pattern đọc được và metres_per_unit.";
            }
        }

        if (! is_numeric($doc['height']['min_m'] ?? null) || ! is_numeric($doc['height']['max_m'] ?? null) || (float) $doc['height']['min_m'] >= (float) $doc['height']['max_m']) {
            $problems[] = 'height.min_m phải nhỏ hơn height.max_m.';
        }

        foreach ([...self::NOT_STATED, ...self::UNDETERMINED] as $reason) {
            if (! is_string($doc['reasons'][$reason] ?? null)) {
                $problems[] = "reasons thiếu {$reason}.";
            }
        }

        if ($problems !== []) {
            return $problems;
        }

        foreach ((array) ($doc['cases'] ?? []) as $index => $case) {
            $got = self::read(['id' => 'CH00', 'description' => (string) ($case['description'] ?? ''), 'pointer' => '/cases/'.$index.'/description'], $doc);

            foreach (['sex', 'height'] as $field) {
                $actual = [$got[$field]['status'], $got[$field]['value'], $got[$field]['reason']];

                if (CanonicalJson::encode($actual) !== CanonicalJson::encode((array) ($case['expect'][$field] ?? []))) {
                    $problems[] = "case #{$index} ({$field}): đọc ".json_encode($actual, JSON_UNESCAPED_UNICODE).', bộ luật chờ '.json_encode($case['expect'][$field] ?? null, JSON_UNESCAPED_UNICODE).'.';
                }
            }
        }

        return $problems;
    }

    /**
     * @return array{0: int, 1: int} the byte range of the attribute a measure stands in: from the break before it to the break after it
     */
    private static function attribute(string $text, int $at, int $end, string $breaks): array
    {
        $from = 0;

        if (preg_match_all(self::regex($breaks), substr($text, 0, $at), $before, PREG_OFFSET_CAPTURE) > 0) {
            $last = end($before[0]);
            $from = (int) $last[1] + strlen((string) $last[0]);
        }

        $to = strlen($text);

        if (preg_match(self::regex($breaks), $text, $after, PREG_OFFSET_CAPTURE, $end) === 1) {
            $to = (int) $after[0][1];
        }

        return [$from, $to];
    }

    /** @return array{status: string, value: mixed, reason: ?string, pointer: ?string, span: ?string} */
    private static function field(string $status, mixed $value, ?string $reason, ?string $pointer, ?string $span): array
    {
        return ['status' => $status, 'value' => $value, 'reason' => $reason, 'pointer' => $pointer, 'span' => $span];
    }

    /** @return string a pattern of the rules as a PHP regular expression: case-insensitive, UTF-8 */
    private static function regex(string $pattern): string
    {
        return '/'.str_replace('/', '\/', $pattern).'/iu';
    }

    /** @return array{json: string, document: array<string, mixed>, sha256: string} */
    private static function load(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $content = file_get_contents(base_path(self::FILE));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Bộ luật đọc thân và chiều cao nhân vật ('.self::FILE.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (($document['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Bộ luật đọc thân và chiều cao nhân vật ('.self::FILE.') không đúng format '.self::FORMAT.'.');
        }

        return self::$loaded = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json)];
    }
}
