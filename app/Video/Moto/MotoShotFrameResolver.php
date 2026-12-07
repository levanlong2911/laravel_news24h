<?php

declare(strict_types=1);

namespace App\Video\Moto;

/**
 * The frames of reference an angle of the opening camera may be measured in when a shot opens, read from the state of
 * the scene at that moment and never from the kind of the target: the location of the shot always; the vehicle only
 * while a placement holds it present at that location; every object of the location that is present there, such as the
 * bench or the fixture a part is clamped on. A part lying on a bench is therefore not measured "from the front of the
 * motorcycle" because its id is a part. A frame says what an angle is measured in; it never states that the target is
 * attached to it. No transform is made here: a frame the 3D module has no transform for is a missing binding there.
 */
final class MotoShotFrameResolver
{
    public const VERSION = 'moto-shots-frame-resolver-v1';

    /**
     * @param  array{placements: array<string, array<string, mixed>>}  $state  MotoShotFilmPlanner::stateAt() of the scene when the shot opens
     * @param  ?string  $location  the location of the shot
     * @param  array<string, mixed>  $index  MotoShotFilmInput::index() of the input
     * @return list<string> the frames an angle may be measured in: location:LOC01, vehicle, object:LOC01/O02
     */
    public static function frames(array $state, ?string $location, array $index): array
    {
        if ($location === null || $location === '') {
            return [];
        }

        $frames = ["location:{$location}"];
        $vehicle = $state['placements']['vehicle'] ?? null;

        if (is_array($vehicle) && ($vehicle['presence'] ?? null) !== 'absent' && in_array($vehicle['location'] ?? '', ['', MotoScenesFilmCheck::UNKNOWN, $location], true)) {
            $frames[] = 'vehicle';
        }

        foreach ((array) ($index['object'] ?? []) as $key => $object) {
            $ref = 'object:'.$key;
            $placed = $state['placements'][$ref] ?? null;

            if (str_starts_with((string) $key, $location.'/') && ($object['present'] ?? true) !== false && ! (is_array($placed) && ($placed['presence'] ?? null) === 'absent')) {
                $frames[] = $ref;
            }
        }

        return $frames;
    }
}
