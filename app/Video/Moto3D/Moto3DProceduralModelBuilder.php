<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Superyacht\Support\CanonicalJson;
use RuntimeException;

/** Pure builder: no DB, image decoding, provider, queue or mutable global state. */
final class Moto3DProceduralModelBuilder
{
    public const VERSION = 'moto-procedural-builder-v1';

    public static function identity(): array
    {
        return ['mode' => 'procedural', 'builder_version' => self::VERSION, 'builder_sha256' => 'sha256:'.hash_file('sha256', __FILE__), 'template_version' => Moto3DProceduralTemplates::VERSION, 'template_sha256' => Moto3DProceduralTemplates::hash(), 'draft_version' => Moto3DModelDraft::DRAFT_VERSION];
    }

    public static function buildKey(string $fingerprint): string
    {
        return CanonicalJson::hash(['source_fingerprint' => $fingerprint, 'builder' => self::identity()]);
    }

    /** @return array{document: array, check: array, build: array} */
    public static function build(array $draft, array $design): array
    {
        $document = $draft['document'];
        $sourceParts = array_column($design['parts'], null, 'id');
        $fills = array_column($draft['fill'], null, 'part_id');
        $assumptions = [];
        foreach ($document['parts'] as &$part) {
            if (! $part['present']) {
                continue;
            }
            $fill = $fills[$part['part_id']];
            if (! is_array($part['extent_mm'])) {
                throw new RuntimeException("Part {$part['part_id']}: chưa có extent để dựng hình.");
            }
            $source = $sourceParts[$part['part_id']];
            $recipe = Moto3DProceduralTemplates::build($part, $source, $design);
            $part['generator'] = $recipe['generator'];
            $part['material'] = self::material($source, $design);
            foreach ($part['variants'] as &$variant) {
                // The template supplies a rough reference silhouette, never a finished custom finish during work.
                $variant['material'] = ['color' => '#888888', 'roughness' => 0.88, 'metalness' => 0.25, 'label' => 'unfinished reference silhouette'];
                $assumptions[] = ['part_id' => $part['part_id'], 'path' => 'variants.'.$variant['state_id'], 'basis' => 'Same reference silhouette, raw neutral material; fabrication topology is unspecified.'];
            }
            unset($variant);
            foreach ($part['joints'] as &$joint) {
                if ($joint['role'] === 'steer' && ($joint['min'] === null || $joint['max'] === null)) {
                    $joint['min'] = -30;
                    $joint['max'] = 30;
                    $assumptions[] = ['part_id' => $part['part_id'], 'path' => 'joints.'.$joint['id'], 'basis' => 'Template steering range ±30 degrees; source pivot and axis retained.'];
                }
                if ($joint['role'] === 'kickstand') {
                    $joint['axis'] = self::standAxis($joint['pivot'], $part['extent_mm'], (float) $document['coordinate']['x_anchor_mm']);
                    $joint['max'] = 95;
                    $assumptions[] = ['part_id' => $part['part_id'], 'path' => 'joints.'.$joint['id'], 'basis' => 'Stand axis = folded direction (design pivot to the far corner of the design extent) × down, so the stand swings from where it lies folded towards the ground; range 0–95 degrees; pivot retained from design; requires visual review.'];
                }
            }
            unset($joint);
            foreach ($fill['fields'] as $field) {
                $path = $field === 'joints.steer' ? $field.'.min' : $field;
                $part['provenance'][] = ['path' => $path, 'kind' => 'derived', 'basis' => self::VERSION.' / '.Moto3DProceduralTemplates::VERSION.' / '.Moto3DProceduralTemplates::RECIPES[$part['kind']].'; design dimensions retained; template assumptions recorded in validation.build.assumptions'];
            }
            foreach ($recipe['assumptions'] as $basis) {
                $assumptions[] = ['part_id' => $part['part_id'], 'path' => 'generator', 'basis' => $basis];
            }
            $assumptions[] = ['part_id' => $part['part_id'], 'path' => 'material', 'basis' => 'First mapped surface color, or neutral #92969B; roughness .55 and metalness .35 are reference presets; one material per part.'];
        }
        unset($part);
        $document = Moto3DModelDraft::rigged($document, $draft['fixed']);
        $check = Moto3DModelCheck::procedural($document, self::context($draft));

        return ['document' => $document, 'check' => $check, 'build' => self::identity() + ['build_key' => self::buildKey($document['source_fingerprint']), 'assumptions' => $assumptions]];
    }

    /**
     * The swing axis of a side stand, from the design: the stand lies folded from its pivot to the far corner of its
     * extent (the corner farthest from the pivot) and swings down to the ground, so the axis is folded × down
     * (vehicle space, +Y up), normalised; a positive joint angle turns the folded stand towards the ground. A stand
     * whose folded direction is vertical swings about the lateral axis.
     *
     * @param  array{0: float|int, 1: float|int, 2: float|int}  $pivot  the joint pivot in vehicle space
     * @param  array<string, mixed>  $extent  the design extent of the stand in millimetres
     * @param  float  $anchorMm  the x anchor of the vehicle frame (coordinate.x_anchor_mm)
     * @return array{0: float, 1: float, 2: float}
     */
    public static function standAxis(array $pivot, array $extent, float $anchorMm): array
    {
        $box = Moto3DCoordinates::extentToThreeBox($extent, $anchorMm);
        $far = null;
        $best = -1.0;
        foreach ([$box['min'][0], $box['max'][0]] as $x) {
            foreach ([$box['min'][1], $box['max'][1]] as $y) {
                foreach ([$box['min'][2], $box['max'][2]] as $z) {
                    $distance = ($x - $pivot[0]) ** 2 + ($y - $pivot[1]) ** 2 + ($z - $pivot[2]) ** 2;
                    if ($distance > $best + 1e-12) {
                        $best = $distance;
                        $far = [$x - $pivot[0], $y - $pivot[1], $z - $pivot[2]];
                    }
                }
            }
        }
        $axis = [$far[2], 0.0, -$far[0]];
        $length = hypot($axis[0], $axis[2]);
        if ($length < 1e-9) {
            return [1.0, 0.0, 0.0];
        }

        return [round($axis[0] / $length, 9) + 0.0, 0.0, round($axis[2] / $length, 9) + 0.0];
    }

    public static function context(array $draft): array
    {
        return ['fixed' => $draft['fixed'], 'fill' => $draft['fill'], 'part_ids' => array_column($draft['document']['parts'], 'part_id')];
    }

    private static function material(array $source, array $design): array
    {
        $palette = array_column((array) ($design['motorcycle']['palette'] ?? []), null, 'id');
        foreach ((array) ($source['surfaces'] ?? []) as $surface) {
            $color = $palette[$surface['color_id'] ?? '']['hex'] ?? null;
            if (is_string($color) && preg_match('/^#[0-9a-f]{6}$/i', $color)) {
                return ['color' => $color, 'roughness' => 0.55, 'metalness' => 0.35, 'label' => 'reference preset / '.$surface['color_id']];
            }
        }

        return ['color' => '#92969B', 'roughness' => 0.55, 'metalness' => 0.35, 'label' => 'neutral reference preset'];
    }
}
