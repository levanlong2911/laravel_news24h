<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Models\VideoRender;

/**
 * Whether a 3D motion reference render ("Video tham chiếu chuyển động", execution_purpose motion_reference) is the approved reference of a shot that Phase 10 may send to video editing. The 3D module answers it; Phase 10 only reads the answer and never decides approval itself.
 */
interface MotionReferenceApprovals
{
    /** @var list<string> the codes a problem may carry; any other is read as motion_reference_unapproved */
    public const CODES = ['motion_reference_unapproved', 'motion_reference_stale', 'motion_reference_other_shot'];

    /**
     * @param  string  $shotId  the shot of the approved shot plan, SCnn_SHnn
     * @param  VideoRender  $render  a finished render of execution purpose motion_reference
     * @param  bool  $strict  false reads only what the 3D records pinned (status, selection, hashes): the read of a page, made for every shot. True also reads the approved sources of the 3D model and of the 3D plan again and compares their fingerprints with the ones the records pinned; it is slow (seconds for one shot) and is asked only for one shot at a time: when a person chooses the reference as the input of a clip or sends the clip, and when a worker is about to upload and send a queued clip
     * @return array{pins: ?array{plan: array{id: string, revision: int, sha256: string}, model: array{id: string, revision: int, sha256: string}, fps: ?int, frames: ?int}, problem: ?array{code: string, message: string, stale?: array{models: list<string>, plans: list<string>}}, diagnostic?: list<array<string, mixed>>} diagnostic, given with the pins of a render that can be sent: the mandatory requirements of what its frames must show that the 3D plan of the render was stored without meeting, empty for a plan that met them all, and read as empty when left out; the 3D shot plan and 3D model the render was exported from, by id, revision and hash, with the frame rate and frames of its export, and why it cannot be sent now: the render is not of this project and shot, its plan is not the approved plan of the shot, its plan or model is no longer approved or needs an update (cần cập nhật) because a source changed; problem null when it can be sent. A strict read that finds a source changed marks the records it names in problem.stale as needing an update before it answers, and its message names what changed
     */
    public function approval(string $projectId, string $shotId, VideoRender $render, bool $strict = false): array;

    /**
     * Marks again the records a strict approval() found changed. A caller that asked inside a database transaction it then rolled back lost those marks with it, and gives them back here after the rollback.
     *
     * @param  array{models?: list<string>, plans?: list<string>}  $records  problem.stale of a strict approval()
     * @return int how many records were marked as needing an update now
     */
    public function markStale(array $records): int;
}
