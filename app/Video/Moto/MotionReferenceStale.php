<?php

declare(strict_types=1);

namespace App\Video\Moto;

use RuntimeException;

/**
 * A motion reference refused because a source of its 3D model or 3D plan changed since they were made. It carries the records the 3D module marked as needing an update, so a caller whose transaction is rolled back by this refusal can mark them again afterwards (MotionReferenceApprovals::markStale()).
 */
final class MotionReferenceStale extends RuntimeException
{
    /**
     * @param  string  $message  why the reference is refused, in Vietnamese, naming what changed
     * @param  array{models: list<string>, plans: list<string>}  $records  the 3D models and 3D shot plans found changed, by id
     */
    public function __construct(string $message, public readonly array $records)
    {
        parent::__construct($message);
    }
}
