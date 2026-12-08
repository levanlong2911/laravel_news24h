<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The camera catalog of a shot plan (moto-camera-catalog-v1): one pinned document that names every camera technique
 * with the directions, path shapes, look modes, easings, parameters and references it takes, the camera properties it
 * controls and the runtime function that performs it, beside the vocabularies, the ranges and the check profile. The
 * schema of the answer, the prompt, the PHP check, the handoff, the 3D bridge and the runtime are all held to it; a run
 * keeps the catalog it was made under in its own context, so it is read again by that catalog and no other.
 */
final class MotoCameraCatalog
{
    public const FORMAT = 'moto-camera-catalog-v1';

    /** @var list<string> the vocabularies of the catalog that are plain lists of words */
    public const VOCABULARIES = ['scales', 'pose_modes', 'vertical_modes', 'look_modes', 'directions', 'path_shapes', 'easings', 'joins', 'ref_roles'];

    /** @var list<string> what a technique declares */
    public const TECHNIQUE_KEYS = ['id', 'behavior', 'runtime', 'motion', 'controls', 'directions', 'path_shapes', 'look_modes', 'easings', 'params', 'refs', 'rules', 'bindings'];

    /** @var list<string> the techniques the 3D runtime plays from a compiled camera plan (CAMERA_PLAN_TECHNIQUES of public/assets/js/moto3d/camera-plan.js): the runtime of a technique is one of them */
    public const RUNTIMES = ['static', 'pan', 'tilt', 'dolly', 'truck', 'pedestal', 'orbit', 'tracking', 'crane', 'follow', 'pov', 'macro_slide', 'rack_focus', 'handheld', 'zoom', 'drone'];

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, array<string, mixed>> the techniques of the catalog by id, in its order
     */
    public static function techniques(array $catalog): array
    {
        return array_column(array_values(array_filter((array) ($catalog['techniques'] ?? []), 'is_array')), null, 'id');
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return ?array<string, mixed> the technique of that id, null when the catalog names none
     */
    public static function technique(array $catalog, string $id): ?array
    {
        return self::techniques($catalog)[$id] ?? null;
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, mixed> what the model is sent of the catalog: the units and axes, the ranges of the opening camera, the unit and range of every parameter, what a direction is measured from, and for each technique what it does and the directions, path shapes, look modes, easings, parameters and reference roles it takes, the techniques an effect may be, the limits of speed, turn rate and acceleration the camera as shown is held to in a 3D build, and the share of a still base camera the check warns above; nothing of the runtime, the bindings or the join thresholds of a 3D build
     */
    public static function projection(array $catalog): array
    {
        return [
            'version' => $catalog['version'] ?? null,
            'units' => $catalog['units'],
            'axes' => $catalog['axes'],
            'opening' => $catalog['opening'],
            'params' => $catalog['params'],
            'direction_basis' => $catalog['direction_basis'],
            'techniques' => array_values(array_map(static fn (array $technique): array => [
                'id' => $technique['id'],
                'behavior' => $technique['behavior'],
                'directions' => $technique['directions'],
                'path_shapes' => $technique['path_shapes'],
                'look_modes' => $technique['look_modes'],
                'easings' => $technique['easings'],
                'params_required' => $technique['params']['required'],
                'params_allowed' => $technique['params']['allowed'],
                'refs_required' => $technique['refs']['required'],
            ], self::techniques($catalog))),
            'effects' => $catalog['effects']['techniques'],
            'motion_limits' => $catalog['profile']['motion'],
            'static_share_warning' => $catalog['profile']['quality']['static_share_warning'],
        ];
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array{format: string, version: string, sha256: string} the pin of a catalog: its format, its version and the hash of its content, as a run, a handoff and a 3D build keep it
     */
    public static function pin(array $catalog): array
    {
        return ['format' => self::FORMAT, 'version' => (string) ($catalog['version'] ?? ''), 'sha256' => \App\Video\Superyacht\Support\CanonicalJson::hash($catalog)];
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return list<string> why the catalog is not one this code reads: another format, a vocabulary that is not a list of distinct words, a technique that misses a field or names a word, a parameter or a role no vocabulary holds, an effect or a legacy move that names no technique; empty when it holds
     */
    public static function problems(array $catalog): array
    {
        $problems = [];

        if (($catalog['format'] ?? null) !== self::FORMAT || ! is_string($catalog['version'] ?? null)) {
            $problems[] = 'format phải là '.self::FORMAT.' và có version';
        }

        foreach (self::VOCABULARIES as $name) {
            $words = $catalog[$name] ?? null;

            if (! is_array($words) || ! array_is_list($words) || $words === [] || count(array_unique($words)) !== count($words) || count(array_filter($words, 'is_string')) !== count($words)) {
                $problems[] = "{$name} phải là danh sách từ khác nhau";
            }
        }

        $keys = array_keys((array) ($catalog['params'] ?? []));
        $ids = [];

        foreach ((array) ($catalog['techniques'] ?? []) as $index => $technique) {
            $id = is_array($technique) && is_string($technique['id'] ?? null) ? $technique['id'] : "techniques.{$index}";

            if (! is_array($technique) || array_diff(self::TECHNIQUE_KEYS, array_keys($technique)) !== []) {
                $problems[] = "{$id}: thiếu ".implode(', ', array_diff(self::TECHNIQUE_KEYS, array_keys((array) $technique)));

                continue;
            }

            if (isset($ids[$id])) {
                $problems[] = "{$id}: lặp lại";
            }

            $ids[$id] = true;

            foreach (['directions' => 'directions', 'path_shapes' => 'path_shapes', 'look_modes' => 'look_modes', 'easings' => 'easings'] as $field => $vocabulary) {
                if ($technique[$field] === [] || array_diff((array) $technique[$field], (array) ($catalog[$vocabulary] ?? [])) !== []) {
                    $problems[] = "{$id}.{$field}: phải là các từ của {$vocabulary}";
                }
            }

            $named = [...(array) ($technique['params']['required'] ?? []), ...(array) ($technique['params']['allowed'] ?? [])];

            if (array_diff($named, $keys) !== [] || count(array_unique($named)) !== count($named)) {
                $problems[] = "{$id}.params: khoá phải có trong params của catalog, mỗi khoá một lần";
            }

            if (array_diff([...(array) ($technique['refs']['required'] ?? []), ...(array) ($technique['refs']['allowed'] ?? [])], (array) ($catalog['ref_roles'] ?? [])) !== []) {
                $problems[] = "{$id}.refs: role phải có trong ref_roles";
            }

            if (! in_array($technique['runtime'], self::RUNTIMES, true)) {
                $problems[] = "{$id}.runtime: phải là một hàm camera của runtime 3D (".implode(', ', self::RUNTIMES).')';
            }
        }

        foreach ((array) ($catalog['effects']['techniques'] ?? []) as $effect) {
            if (! isset($ids[$effect])) {
                $problems[] = "effects: {$effect} không phải kỹ thuật của catalog";
            }
        }

        foreach ((array) ($catalog['legacy_moves'] ?? []) as $move => $read) {
            if (isset($read['technique']) && ! isset($ids[$read['technique']])) {
                $problems[] = "legacy_moves.{$move}: {$read['technique']} không phải kỹ thuật của catalog";
            }
        }

        return $problems;
    }
}
