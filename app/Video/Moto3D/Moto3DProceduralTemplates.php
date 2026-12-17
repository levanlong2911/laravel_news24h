<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Moto3D\Templates\Bodywork;
use App\Video\Moto3D\Templates\BoundTube;
use App\Video\Moto3D\Templates\Chassis;
use App\Video\Moto3D\Templates\Fittings;
use App\Video\Moto3D\Templates\PartFrame;
use App\Video\Moto3D\Templates\Pieces;
use App\Video\Moto3D\Templates\Powertrain;
use App\Video\Moto3D\Templates\RunningGear;
use App\Video\Moto3D\Templates\Surfaces;
use RuntimeException;

/** The recipes that draw each part of a design in code, one per part kind (Templates/): pieces with their own material,
 * laid out from the extent, the technical points, the joints and the top line of the design.
 * Source anchors are never moved; every piece is held inside the extent of its part; all unspecified topology is a
 * versioned production assumption. Deliberately no name/id matching, prose-to-number extraction, or catch-all box fallback.
 */
final class Moto3DProceduralTemplates
{
    public const VERSION = 'moto-procedural-templates-v14';

    public const RECIPES = [
        'frame' => 'frame', 'front_suspension' => 'fork', 'rear_suspension' => 'shock',
        'front_wheel' => 'wheel', 'rear_wheel' => 'wheel',
        'front_brake' => 'disc', 'rear_brake' => 'disc',
        'engine' => 'engine', 'transmission' => 'gearbox', 'primary_drive' => 'covers', 'intake' => 'intake',
        'cover' => 'covers', 'side_panel' => 'panels', 'exhaust' => 'exhaust', 'fuel_tank' => 'tank',
        'seat' => 'seat', 'front_fender' => 'fender', 'rear_fender' => 'fender', 'tail' => 'tail',
        'swingarm' => 'swingarm', 'final_drive' => 'belt', 'handlebar' => 'bar',
        'hand_controls' => 'hands', 'foot_controls' => 'feet', 'instruments' => 'instrument',
        'headlight' => 'headlight', 'taillight' => 'taillight', 'turn_signal' => 'signals',
        'mirror' => 'mirror', 'license_plate' => 'plate', 'side_stand' => 'stand', 'electrics' => 'electrics',
    ];

    /** @var array<string, list<string>> the kinds built only from a geometry binding of Moto3DPartGeometryBindings, with the profiles each takes */
    public const PROFILES = ['equipment' => ['straight_tube']];

    /** @var array<string, list<string>> the kinds built by the recipe of their kind that a geometry binding may refine, with the profiles each takes: the recipe stays, the binding brings what the design relates to it */
    public const OPTIONAL_PROFILES = ['fuel_tank' => ['crest_under_tube']];

    /** @var list<string> the recipes that repeat an element as many times as the design counts it: they refuse a part that counts several groups */
    public const COUNTED = ['wheel', 'exhaust', 'signals', 'covers'];

    /** Every file a recipe runs: a code change invalidates the build key even if its author forgot to bump VERSION. */
    public static function hash(): string
    {
        $files = [__FILE__, ...(glob(__DIR__.'/Templates/*.php') ?: [])];
        sort($files);

        return 'sha256:'.hash('sha256', implode("\n", array_map(static fn (string $file): string => basename($file).' '.hash_file('sha256', $file), $files)));
    }

    /**
     * @param  string  $kind  the kind of a part
     * @return list<string> the profiles of Moto3DPartGeometryBindings a part of that kind may be built by: those it is built only by (PROFILES), then those that refine the recipe of its kind (OPTIONAL_PROFILES)
     */
    public static function profilesOf(string $kind): array
    {
        return [...(self::PROFILES[$kind] ?? []), ...(self::OPTIONAL_PROFILES[$kind] ?? [])];
    }

    /**
     * @param  array<string, mixed>  $row  the part as the model draft gives it
     * @param  array<string, mixed>  $source  the part as the design gives it
     * @param  array<string, mixed>  $design
     * @param  ?array<string, mixed>  $geometryBinding  the binding Moto3DPartGeometryBindings::resolve() gave the part; null for a part without one
     * @return array{generator: array<string, mixed>, material: array<string, mixed>, assumptions: list<string>, recipe: string} recipe: what the part was built by — its profile when its kind is built only by a binding, the recipe of its kind otherwise (a binding of OPTIONAL_PROFILES refines it)
     */
    public static function build(array $row, array $source, array $design, ?array $geometryBinding = null): array
    {
        $recipe = match (true) {
            $geometryBinding !== null => self::profile($row, $geometryBinding),
            isset(self::PROFILES[$row['kind']]) => throw new RuntimeException("Part {$row['part_id']}: loại {$row['kind']} chỉ dựng theo binding hình học (profile ".implode(', ', self::PROFILES[$row['kind']]).'); chưa có binding cho part này trong '.Moto3DPartGeometryBindings::FILE.'.'),
            default => self::RECIPES[$row['kind']] ?? throw new RuntimeException("Part {$row['part_id']}: chưa có template cho loại {$row['kind']}."),
        };
        $origin = $row['transform']['position'] ?? null;
        if (! is_array($origin) || count($origin) !== 3 || array_filter($origin, static fn (mixed $value): bool => (! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) !== []) {
            throw new RuntimeException("Part {$row['part_id']} · transform.position: phải có ba số hữu hạn.");
        }
        $f = new PartFrame($row, $source, $design);
        $count = in_array($recipe, self::COUNTED, true) ? self::count($source) : 0;
        $p = new Pieces(self::material($recipe, $f->surfaces));
        $notes = match ($recipe) {
            'wheel' => RunningGear::wheel($f, $p, $count),
            'disc' => RunningGear::brake($f, $p),
            'fork' => RunningGear::fork($f, $p),
            'swingarm' => RunningGear::swingarm($f, $p),
            'shock' => RunningGear::shock($f, $p),
            'belt' => RunningGear::drive($f, $p),
            'engine' => Powertrain::engine($f, $p, Powertrain::cylinders($source)),
            'gearbox' => Powertrain::gearbox($f, $p),
            'covers' => Powertrain::covers($f, $p, $count),
            'intake' => Powertrain::intake($f, $p),
            'exhaust' => Powertrain::exhaust($f, $p, $count),
            'tank' => Bodywork::tank($f, $p, $geometryBinding),
            'seat' => Bodywork::seat($f, $p),
            'tail' => Bodywork::tail($f, $p),
            'panels' => Bodywork::panels($f, $p),
            'fender' => Bodywork::fender($f, $p),
            'frame' => Chassis::frame($f, $p),
            'bar' => Chassis::handlebar($f, $p),
            'hands' => Chassis::hands($f, $p),
            'feet' => Chassis::feet($f, $p),
            'mirror' => Chassis::mirror($f, $p),
            'stand' => Chassis::stand($f, $p),
            'instrument' => Fittings::instrument($f, $p),
            'headlight' => Fittings::headlight($f, $p),
            'taillight' => Fittings::taillight($f, $p),
            'signals' => Fittings::signals($f, $p, $count),
            'plate' => Fittings::plate($f, $p),
            'electrics' => Fittings::electrics($f, $p),
            'straight_tube' => BoundTube::straight($f, $p, $geometryBinding),
        };
        $notes = [...$notes, ...$p->lugs($f, in_array($recipe, ['frame', 'fork', 'swingarm', 'bar'], true) ? null : Surfaces::dark())];
        if (($geometryBinding['profile'] ?? null) === 'crest_under_tube') {
            $notes = [...$notes, ...BoundTube::links($f, $p->built(), $geometryBinding['tube'])];
        }
        // A bound tube stands where the two points of the design put it: it is never moved or pressed to fit the extent.
        $over = $recipe === 'straight_tube' ? 0.0 : $p->fit($f);

        return [
            'generator' => $p->generator(),
            'material' => $p->material,
            'assumptions' => [
                "{$recipe}: topology and unspecified sections follow ".self::VERSION.'; design extent and anchors retained.',
                ...$notes,
                ...($over > 0.001 ? ['Pieces that stood out of the extent by up to '.round($over * 1000, 1).' mm were moved or pressed back inside it.'] : []),
                ...$f->surfaces->assumptions(),
            ],
            'recipe' => $recipe,
        ];
    }

    /**
     * @param  array<string, mixed>  $row  the part of the draft
     * @param  array<string, mixed>  $geometryBinding  the binding Moto3DPartGeometryBindings::resolve() gave it
     * @return string the recipe the part is built by: the profile for a kind built only by a binding (PROFILES), the recipe of its kind for one the binding refines (OPTIONAL_PROFILES)
     *
     * @throws RuntimeException when the binding is of another part or its kind is not built by that profile
     */
    private static function profile(array $row, array $geometryBinding): string
    {
        if (($geometryBinding['part_id'] ?? null) !== $row['part_id'] || ! in_array($geometryBinding['profile'] ?? null, self::profilesOf((string) $row['kind']), true)) {
            throw new RuntimeException("Part {$row['part_id']} · binding ".($geometryBinding['binding_id'] ?? '?').' · profile: loại '.$row['kind'].' không dựng theo profile '.($geometryBinding['profile'] ?? '?').'.');
        }

        return isset(self::PROFILES[$row['kind']]) ? $geometryBinding['profile'] : self::RECIPES[$row['kind']];
    }

    /** @return array<string, mixed> the material most pieces of a part are made of: the first surface that is not its tyre, grip, glass or filter */
    private static function material(string $recipe, Surfaces $surfaces): array
    {
        return match ($recipe) {
            'wheel' => $surfaces->notOf(0, 'rubber') ?? Surfaces::plain('aluminium', 'wheel'),
            'disc' => $surfaces->of('stainless', 'iron', 'steel', 'chrome') ?? $surfaces->first(),
            'belt' => $surfaces->of('rubber') ?? $surfaces->first(),
            'hands' => $surfaces->of('aluminium', 'stainless', 'steel', 'chrome', 'titanium', 'plastic', 'composite') ?? $surfaces->notOf(0, 'rubber', 'leather', 'cloth') ?? Surfaces::dark(),
            'intake' => $surfaces->notOf(0, 'paper', 'cloth', 'glass') ?? Surfaces::dark(),
            'headlight', 'instrument' => $surfaces->notOf(0, 'glass') ?? Surfaces::dark(),
            'taillight', 'signals' => $surfaces->notOf(0, 'glass') ?? Surfaces::dark(),
            default => $surfaces->first(),
        };
    }

    /** Numeric counts only; multiple named groups need a specialised recipe rather than guessing which to repeat. */
    private static function count(array $part): int
    {
        $counts = array_values(array_filter(array_column((array) ($part['elements'] ?? []), 'count'), static fn ($n): bool => is_int($n) && $n > 0));
        if (count($counts) > 1) {
            throw new RuntimeException("Part {$part['id']}: nhiều nhóm phần tử; template chưa hỗ trợ cách bố trí này.");
        }

        return $counts[0] ?? 0;
    }
}
