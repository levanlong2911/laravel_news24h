<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use InvalidArgumentException;
use RuntimeException;

/**
 * The render policy of the 3D checks as released (Moto3DRenderPolicy-1.2.0.json; 1.0.0 and 1.1.0 kept as released): how a
 * problem is treated when a shot is
 * planned, checked and rendered. The 3D video is a motion reference: in the mode reference_readable (the default of the
 * code planner and the batch) an error whose code the policy lists as a warning is kept as a warning with its evidence
 * and the shot is planned and rendered anyway; every other error blocks (schema or structure, a pinned asset, a technical
 * render failure, a step with no performed motion, a wrong model or part), and so does a problem of a mandatory
 * visibility requirement of the source whatever its code (the block class content: mandatory()) and a contact an action
 * needs to be performed (the block class action_contact: requiredContact()). In the mode strict
 * nothing changes: every error refuses. Step times, events and actors never move. Readable references may adjust a camera path/azimuth with
 * explicit evidence; reference_relaxed keeps the source camera numbers. A plan pins the file by
 * id, version, sha256 and mode (pin()); the JS runtime reads the same document by the same keys.
 */
final class Moto3DRenderPolicy
{
    public const FILE = 'resources/ai/moto/3d/Moto3DRenderPolicy-1.2.0.json';

    public const FORMAT = 'moto-3d-render-policy-v1';

    public const ID = 'moto-3d-render-policy';

    public const STRICT = 'strict';

    public const RELAXED = 'reference_relaxed';

    public const READABLE = 'reference_readable';

    /** @var string the label of a shot, a render or a batch whose only failing problems are those of the block classes content and action_contact (contentSplit()): its file is a diagnostic, never a pass */
    public const CONTENT_LABEL = 'Chưa đạt nội dung';

    /** @var ?array{json: string, document: array<string, mixed>, sha256: string, warnings: array<string, array<string, mixed>>} */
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

    /** @return string the mode used when none is asked: the default of the code planner and the batch */
    public static function defaultMode(): string
    {
        return (string) self::document()['default_mode'];
    }

    /**
     * @param  mixed  $given  a mode, a pin (pin()) or null
     * @param  ?string  $fallback  the mode when nothing is given; the default mode of the file when null
     * @return string the mode asked
     *
     * @throws InvalidArgumentException when the mode is not one of the file
     */
    public static function mode(mixed $given, ?string $fallback = null): string
    {
        $mode = is_array($given) ? ($given['mode'] ?? null) : $given;
        $mode = is_string($mode) && $mode !== '' ? $mode : ($fallback ?? self::defaultMode());

        if (! isset(self::document()['modes'][$mode])) {
            throw new InvalidArgumentException("Chính sách render 3D không có chế độ {$mode}.");
        }

        return $mode;
    }

    /**
     * @param  array<string, mixed>  $context  the context of a check or of the compiler
     * @return string the mode a check runs in: context.policy (a mode or a pin), strict when the context names none
     */
    public static function of(array $context): string
    {
        return self::mode($context['policy'] ?? null, self::STRICT);
    }

    /** @return bool whether a mode turns the listed errors into warnings */
    public static function relaxed(?string $mode): bool
    {
        return (self::document()['modes'][self::mode($mode)]['relaxed'] ?? false) === true;
    }

    /**
     * @param  ?string  $mode  the mode pinned; the default mode when null
     * @return array{id: string, version: string, sha256: string, mode: string} what a plan, a planning key and a render request pin
     */
    public static function pin(?string $mode = null): array
    {
        return ['id' => self::ID, 'version' => self::version(), 'sha256' => self::sha256(), 'mode' => self::mode($mode)];
    }

    /** @return ?array{code: string, as?: string, class: string, measure: string, description: string} the warning rule of a code, null when the policy lists none (the code blocks) */
    public static function rule(string $code): ?array
    {
        return self::load()['warnings'][$code] ?? null;
    }

    /** Explicit mode overrides; structural, source-event and pin checks have no overrides. */
    private static function modeRule(string $code, string $mode): ?array
    {
        foreach ((array) (self::document()['modes'][$mode]['warning_overrides'] ?? []) as $rule) {
            if (($rule['code'] ?? null) === $code && $code === 'camera.azimuth') return $rule;
        }
        return self::rule($code);
    }

    private static function problemRule(array $problem, string $mode): ?array
    {
        if (self::mandatory($problem) || self::requiredContact($problem)) {
            return null;
        }

        $code = (string) ($problem['code'] ?? '');
        if ($mode === self::READABLE && $code === 'camera.source_changed' && ($problem['expected']['field'] ?? null) === 'azimuth_deg') $code = 'camera.azimuth';
        return self::modeRule($code, $mode);
    }

    /**
     * @param  array<string, mixed>  $problem  a problem of Moto3DExecutionCheck::problem()
     * @return bool whether the problem names a mandatory requirement of composition.required (requirement_id, mandatory true) and the policy has a block class for such requirements (requirements: mandatory): such a problem is never relaxed
     */
    public static function mandatory(array $problem): bool
    {
        if (! is_string($problem['requirement_id'] ?? null) || ($problem['mandatory'] ?? null) !== true) {
            return false;
        }

        foreach ((array) (self::document()['block']['classes'] ?? []) as $class) {
            if (is_array($class) && ($class['requirements'] ?? null) === 'mandatory') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $problem  a problem of Moto3DExecutionCheck::problem()
     * @return bool whether the problem is a contact an action needs to be performed (contact_required true) and the policy has a block class for such contacts (contacts: required): such a problem is never relaxed and its binding is not performed
     */
    public static function requiredContact(array $problem): bool
    {
        if (($problem['contact_required'] ?? null) !== true) {
            return false;
        }

        foreach ((array) (self::document()['block']['classes'] ?? []) as $class) {
            if (is_array($class) && ($class['contacts'] ?? null) === 'required') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<mixed>  $problems  problems of Moto3DExecutionCheck::problem()
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} the problems of every other kind, and the errors of the block classes content and action_contact (an error of a mandatory requirement: mandatory(); a contact an action needs: requiredContact()): those block the acceptance of the shot, never the rendering of its diagnostic file
     */
    public static function contentSplit(array $problems): array
    {
        $other = [];
        $content = [];

        foreach ($problems as $problem) {
            if (! is_array($problem)) {
                continue;
            }

            if (($problem['severity'] ?? 'error') === 'error' && (self::mandatory($problem) || self::requiredContact($problem))) {
                $content[] = $problem;
            } else {
                $other[] = $problem;
            }
        }

        return [$other, $content];
    }

    /** @return ?string the block class of a code (structure, asset, render, no_motion, identity), unlisted for a code neither list names, null for a code the policy lists as a warning */
    public static function blockClass(string $code): ?string
    {
        if (self::rule($code) !== null) {
            return null;
        }

        foreach ((array) self::document()['block']['classes'] as $class) {
            if (in_array($code, (array) $class['codes'], true)) {
                return (string) $class['id'];
            }

            foreach ((array) $class['prefixes'] as $prefix) {
                if (str_starts_with($code, (string) $prefix)) {
                    return (string) $class['id'];
                }
            }
        }

        return 'unlisted';
    }

    /**
     * @param  array<string, mixed>  $problem  a problem of Moto3DExecutionCheck::problem()
     * @return bool whether the problem refuses in a mode: an error in strict; in a relaxed mode an error the policy does not list as a warning
     */
    public static function blocks(array $problem, ?string $mode = null): bool
    {
        if (($problem['severity'] ?? 'error') !== 'error') {
            return false;
        }

        $mode = self::mode($mode);
        return ! self::relaxed($mode) || self::problemRule($problem, $mode) === null;
    }

    /**
     * The problems as a mode treats them. Strict: unchanged. Relaxed: an error whose code the policy lists — and that is
     * not the problem of a mandatory requirement (mandatory()) nor a contact an action needs (requiredContact()) — becomes a warning, its code the policy code (as) when the rule gives one, with what the policy did under the key policy (id,
     * mode, class, was: the code it came with, and speed_factor for a compressed action); every other problem is kept as
     * it is, an error still blocking.
     *
     * @param  list<array<string, mixed>>  $problems
     * @return list<array<string, mixed>>
     */
    public static function apply(array $problems, ?string $mode = null): array
    {
        $mode = self::mode($mode);

        if (! self::relaxed($mode)) {
            return array_values($problems);
        }

        $out = [];

        foreach ($problems as $problem) {
            $rule = is_array($problem) ? self::problemRule($problem, $mode) : null;

            if (! is_array($problem) || ($problem['severity'] ?? 'error') !== 'error' || $rule === null) {
                $out[] = $problem;

                continue;
            }

            $was = (string) $problem['code'];
            $note = ['id' => self::ID, 'mode' => $mode, 'class' => (string) $rule['class'], 'was' => $was];

            if ($rule['class'] === 'timing') {
                $note['speed_factor'] = self::speedFactor($problem);
            }

            $out[] = array_replace($problem, ['code' => (string) ($rule['as'] ?? $was), 'severity' => 'warning', 'policy' => $note]);
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $problems
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>} the problems that refuse (severity error) and the warnings
     */
    public static function split(array $problems): array
    {
        $errors = [];
        $warnings = [];

        foreach ($problems as $problem) {
            if (! is_array($problem)) {
                continue;
            }

            if (($problem['severity'] ?? 'error') === 'error') {
                $errors[] = $problem;
            } else {
                $warnings[] = $problem;
            }
        }

        return [$errors, $warnings];
    }

    /**
     * @param  array<string, mixed>  $problem  a duration problem of the compiler, the solver or the planner
     * @return ?float how many times faster than its natural limit the action is played inside its step (the time it needs at the limit over the time it is given), null when the problem gives no such pair of numbers
     */
    public static function speedFactor(array $problem): ?float
    {
        $expected = $problem['expected'] ?? null;
        $actual = $problem['actual'] ?? null;
        $check = is_array($actual) && is_array($actual['check'] ?? null) ? $actual['check'] : null;

        if ($check !== null && ($factor = self::speedFactor($check)) !== null) {
            return $factor;
        }

        $pairs = [
            [is_array($expected) ? ($expected['min_ms'] ?? null) : null, is_array($actual) ? ($actual['ms'] ?? $actual['step_ms'] ?? null) : null],
            [is_array($expected) ? ($expected['min'] ?? null) : null, is_array($actual) ? ($actual['step_ms'] ?? null) : $actual],
            [is_array($actual) ? ($actual['need_ms'] ?? null) : null, is_array($expected) ? ($expected['window_ms'] ?? null) : null],
            [is_array($actual) ? max((float) ($actual['walk_ms'] ?? 0), (float) ($actual['carry_ms'] ?? 0)) ?: null : null, is_array($expected) ? (max((float) ($expected['approach_ms'] ?? 0), (float) ($expected['travel_ms'] ?? 0)) ?: null) : null],
        ];

        foreach ($pairs as [$needed, $given]) {
            if (is_numeric($needed) && is_numeric($given) && (float) $given > 0 && (float) $needed > 0) {
                return round((float) $needed / (float) $given, 3);
            }
        }

        return null;
    }

    /**
     * @param  ?array<string, mixed>  $document  another policy document of the same format, the released file when null
     * @return list<string> what is wrong with the structure of the document; empty when it is sound
     */
    public static function problems(?array $document = null): array
    {
        $document ??= self::document();
        $found = [];

        if (($document['format'] ?? null) !== self::FORMAT || ! is_string($document['version'] ?? null)) {
            $found[] = 'format/version: không đúng '.self::FORMAT.'.';
        }

        $modes = (array) ($document['modes'] ?? []);

        if (! isset($modes[self::STRICT], $modes[self::RELAXED]) || ! isset($modes[$document['default_mode'] ?? ''])) {
            $found[] = 'modes: thiếu strict, reference_relaxed hoặc default_mode không thuộc modes.';
        }

        foreach ($modes as $id => $mode) {
            if (! is_array($mode) || ! is_bool($mode['relaxed'] ?? null)) {
                $found[] = "modes.{$id}: thiếu relaxed (bool).";
            }
            foreach ((array) ($mode['warning_overrides'] ?? []) as $rule) {
                if ($id !== self::READABLE || ($rule['code'] ?? null) !== 'camera.azimuth'
                    || ! is_string($rule['class'] ?? null) || ! is_string($rule['measure'] ?? null)) {
                    $found[] = "modes.{$id}: only reference_readable may override camera.azimuth, with class and measure.";
                }
            }
        }

        $blocked = [];

        foreach ((array) ($document['block']['classes'] ?? []) as $index => $class) {
            if (! is_array($class) || ! is_string($class['id'] ?? null) || ! is_array($class['codes'] ?? null) || ! is_array($class['prefixes'] ?? null)) {
                $found[] = "block.classes.{$index}: thiếu id, codes hoặc prefixes.";

                continue;
            }

            foreach ($class['codes'] as $code) {
                $blocked[(string) $code] = true;
            }
        }

        if (($document['block']['unlisted'] ?? null) !== true || $blocked === []) {
            $found[] = 'block: unlisted phải là true và phải có ít nhất một lớp chặn.';
        }

        $seen = [];

        foreach ((array) ($document['warnings'] ?? []) as $index => $rule) {
            $code = is_array($rule) ? ($rule['code'] ?? null) : null;

            if (! is_string($code) || ! is_string($rule['class'] ?? null) || ! is_string($rule['measure'] ?? null) || $rule['measure'] === '') {
                $found[] = "warnings.{$index}: thiếu code, class hoặc measure.";

                continue;
            }

            if (isset($seen[$code]) || isset($blocked[$code])) {
                $found[] = "warnings.{$index}: {$code} lặp lại hoặc cũng nằm trong danh sách chặn.";
            }

            $seen[$code] = true;
        }

        foreach ((array) ($document['warnings'] ?? []) as $index => $rule) {
            if (is_array($rule) && isset($rule['as']) && ! isset($seen[(string) $rule['as']])) {
                $found[] = "warnings.{$index}: mã chính sách {$rule['as']} không có luật riêng.";
            }
        }

        return $found;
    }

    /**
     * @return array{json: string, document: array<string, mixed>, sha256: string, warnings: array<string, array<string, mixed>>}
     *
     * @throws RuntimeException when the file cannot be read or is not sound
     */
    private static function load(): array
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        $content = file_get_contents(base_path(self::FILE));

        if ($content === false || trim($content) === '') {
            throw new RuntimeException('Chính sách render 3D ('.self::FILE.') không đọc được.');
        }

        $json = str_replace("\r\n", "\n", $content);
        $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $problems = self::problems($document);

        if ($problems !== []) {
            throw new RuntimeException('Chính sách render 3D ('.self::FILE.') không hợp lệ: '.implode(' ', $problems));
        }

        return self::$loaded = ['json' => $json, 'document' => $document, 'sha256' => 'sha256:'.hash('sha256', $json), 'warnings' => array_column((array) $document['warnings'], null, 'code')];
    }
}
