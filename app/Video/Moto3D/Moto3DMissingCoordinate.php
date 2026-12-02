<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use RuntimeException;

/** A design point lacks a coordinate the data does not allow to assume (Moto3DCoordinates::designToThree). */
final class Moto3DMissingCoordinate extends RuntimeException
{
    public function __construct(public readonly string $axis, public readonly ?string $label = null)
    {
        parent::__construct(trim((string) preg_replace('/\s+/', ' ', 'Design point '.($label ?? '').' has no '.$axis)));
    }
}
