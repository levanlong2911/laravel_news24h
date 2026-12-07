<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Models\VideoRender;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Video\Moto\MotionReferenceApprovals;
use App\Video\Moto\MotionReferenceStale;
use App\Video\Render\Enums\RenderStatus;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Str;

/**
 * The 3D motion reference ("Video tham chiếu chuyển động") a Phase 10 clip of input video_3d is edited from: the render a person chose, read and checked as it stands now. It is only ever a source of a clip, never a clip: its row keeps execution purpose motion_reference and nothing here selects, approves or sends it.
 */
final class MotoClipVideo3DService
{
    /** @var string the MIME type of the file of a motion reference */
    public const MIME = 'video/mp4';

    public function __construct(
        private readonly VideoRenderRepositoryInterface $renders,
        private readonly FilesystemFactory $storage,
        private readonly ?MotionReferenceApprovals $approvals = null,
    ) {}

    /**
     * @param  string  $shotId  the shot of the approved shot plan, SCnn_SHnn
     * @param  ?string  $renderId  source_3d_render_id of the settings of the shot
     * @param  bool  $strict  false for the read of a page: the approval is read from what the 3D records pinned. True when a person chooses the reference as the input of a clip or sends the clip: the approved sources of its 3D model and 3D plan are read again (slow, one shot), and a reference whose sources changed is refused as motion_reference_stale with the records marked as needing an update in blocked.stale
     * @return array{reference: ?array{render_id: string, shot_id: string, plan: array{id: string, revision: int, sha256: string}, model: array{id: string, revision: int, sha256: string}, artifact: array{disk: string, path: string, sha256: string, bytes: int, mime: string}, duration_ms: ?int, width: ?int, height: ?int, fps: ?int, frames: ?int}, blocked: ?array{code: string, message: string, stale?: array{models: list<string>, plans: list<string>}}} the motion reference with what it was exported from and its file, read now; or why it cannot be sent: none chosen, not a motion reference, not finished, not approved or stale for the shot (MotionReferenceApprovals), or its file missing or changed. Its length, size and frame rate are judged by the media policy of the clip (MotoClipPlanBuilder::sourceVideoProblem())
     */
    public function reference(string $projectId, string $shotId, ?string $renderId, bool $strict = false): array
    {
        $subject = 'Shot '.$shotId;

        if ($renderId === null || ! Str::isUuid($renderId)) {
            return self::blocked('motion_reference_missing', $subject.' chưa chọn Video tham chiếu chuyển động đã duyệt — chọn ở khối Tham chiếu chuyển động 3D.');
        }

        $render = $this->renders->findMotionReference($renderId);

        if ($render === null) {
            return self::blocked('motion_reference_invalid', $subject.': lượt '.substr($renderId, 0, 8).' không phải Video tham chiếu chuyển động — chọn lại ở khối Tham chiếu chuyển động 3D.');
        }

        if ($render->execution_status !== RenderStatus::SUCCEEDED || trim((string) $render->artifact_path) === '' || preg_match('/^[a-f0-9]{64}$/', (string) $render->primary_artifact_hash) !== 1) {
            return self::blocked('motion_reference_unfinished', $subject.': Video tham chiếu chuyển động '.substr($renderId, 0, 8).' chưa xuất xong hoặc không có file đã kiểm.');
        }

        if ($this->approvals === null) {
            return self::blocked('motion_reference_unapproved', $subject.': chưa đọc được trạng thái duyệt của Video tham chiếu chuyển động — module 3D chưa nối; không gửi.');
        }

        $approval = $this->approvals->approval($projectId, $shotId, $render, $strict);
        $problem = is_array($approval['problem'] ?? null) ? $approval['problem'] : null;

        if ($problem !== null) {
            $code = in_array($problem['code'] ?? null, MotionReferenceApprovals::CODES, true) ? (string) $problem['code'] : 'motion_reference_unapproved';
            $refused = self::blocked($code, $subject.': '.(string) ($problem['message'] ?? 'Video tham chiếu chuyển động chưa được duyệt cho shot này.'));

            if (is_array($problem['stale'] ?? null)) {
                $refused['blocked']['stale'] = ['models' => array_values((array) ($problem['stale']['models'] ?? [])), 'plans' => array_values((array) ($problem['stale']['plans'] ?? []))];
            }

            return $refused;
        }

        $pins = is_array($approval['pins'] ?? null) ? $approval['pins'] : null;

        if ($pins === null || ! is_string($pins['plan']['id'] ?? null) || ! is_string($pins['plan']['sha256'] ?? null) || ! is_string($pins['model']['id'] ?? null) || ! is_string($pins['model']['sha256'] ?? null)) {
            return self::blocked('motion_reference_unapproved', $subject.': Video tham chiếu chuyển động không ghi kế hoạch 3D và mô hình 3D nó được xuất từ.');
        }

        $file = $this->file($render);

        if (is_string($file)) {
            return self::blocked($file === 'missing' ? 'motion_reference_file_missing' : 'motion_reference_hash_mismatch', $subject.': file của Video tham chiếu chuyển động '.($file === 'missing' ? 'không còn trên đĩa' : 'khác hash đã ghi').' — không gửi.');
        }

        $stored = (array) ($render->artifact_manifest['artifacts'][0] ?? []);
        $request = json_decode((string) $render->render_request_json, true);

        return ['reference' => [
            'render_id' => (string) $render->id,
            'shot_id' => $shotId,
            'plan' => ['id' => (string) $pins['plan']['id'], 'revision' => (int) ($pins['plan']['revision'] ?? 0), 'sha256' => (string) $pins['plan']['sha256']],
            'model' => ['id' => (string) $pins['model']['id'], 'revision' => (int) ($pins['model']['revision'] ?? 0), 'sha256' => (string) $pins['model']['sha256']],
            'artifact' => $file,
            'duration_ms' => $render->duration_ms === null ? null : (int) $render->duration_ms,
            'width' => $render->width === null ? null : (int) $render->width,
            'height' => $render->height === null ? null : (int) $render->height,
            'fps' => is_int($pins['fps'] ?? null) ? $pins['fps'] : (is_int($stored['fps'] ?? null) ? $stored['fps'] : null),
            'frames' => is_int($pins['frames'] ?? null) ? $pins['frames'] : (is_int($stored['frames'] ?? null) ? $stored['frames'] : null),
            'reference_kind' => $request['reference_kind'] ?? null,
            'unperformed' => array_values(array_filter((array) ($request['unperformed'] ?? []), 'is_string')),
        ], 'blocked' => null];
    }

    /**
     * Whether a motion reference was exported from a plan of camera and layout only (Video3DShotService::LAYOUT_ONLY): its request pinned reference_kind layout_only and the bindings it does not perform.
     *
     * @param  ?string  $renderId  source_3d_render_id a person chooses
     * @return ?list<string> the bindings the video does not perform when it is camera and layout only, null for any other render (or none)
     */
    public function layoutOnly(?string $renderId): ?array
    {
        $render = $renderId === null || ! Str::isUuid($renderId) ? null : $this->renders->findMotionReference($renderId);
        $spec = $render === null ? null : json_decode((string) $render->render_request_json, true);

        if (! is_array($spec) || ($spec['reference_kind'] ?? null) !== Video3DShotService::LAYOUT_ONLY) {
            return null;
        }

        return array_values(array_map('strval', array_filter((array) ($spec['unperformed'] ?? []), 'is_string')));
    }

    /**
     * @param  array<string, mixed>  $pin  the source_video a clip or a request pinned
     * @param  bool  $strict  reference(): true before the clip is sent, false for the read of a page
     * @return bool whether that render is still the approved motion reference of the shot, exported from the same 3D plan and model, with the same file
     *
     * @throws MotionReferenceStale when a strict read finds that a source of its 3D model or 3D plan changed; the records are already marked, and a caller that rolls its transaction back gives them to markStale() afterwards
     */
    public function stillHolds(string $projectId, string $shotId, array $pin, bool $strict = false): bool
    {
        $read = $this->reference($projectId, $shotId, is_string($pin['render_id'] ?? null) ? $pin['render_id'] : null, $strict);

        if ($strict && is_array($read['blocked']['stale'] ?? null)) {
            throw new MotionReferenceStale((string) $read['blocked']['message'], $read['blocked']['stale']);
        }

        return $read['reference'] !== null && self::samePins($read['reference'], $pin);
    }

    /**
     * @param  array<string, mixed>  $now  reference()['reference'] read now
     * @param  array<string, mixed>  $pin  the source_video a clip or a request pinned
     * @return bool whether the reference stands on the 3D plan, the 3D model and the file that were pinned, each by id and hash
     */
    private static function samePins(array $now, array $pin): bool
    {
        return ($now['plan']['id'] ?? null) === ($pin['plan']['id'] ?? null) && ($now['plan']['sha256'] ?? null) === ($pin['plan']['sha256'] ?? null)
            && ($now['model']['id'] ?? null) === ($pin['model']['id'] ?? null) && ($now['model']['sha256'] ?? null) === ($pin['model']['sha256'] ?? null)
            && ($now['artifact']['sha256'] ?? null) === ($pin['artifact']['sha256'] ?? null);
    }

    /**
     * The check of a worker right before it sends a queued clip of input video_3d: the strict read of reference() for the source video its request pinned, made after the row was queued, when the sources may have changed since the click.
     *
     * @param  array<string, mixed>  $pin  the source_video the request pinned (moto_clip.source_video)
     * @return ?array{code: string, message: string, stale?: array{models: list<string>, plans: list<string>}} null while that render is still the approved motion reference of the shot, exported from the same 3D plan and model, with the same file, and the approved sources of that plan and model are the ones they pinned; else why it is not sent: the reason of reference() — motion_reference_stale with the records marked as needing an update when a source changed — or motion_reference_changed when the reference now stands on another plan, model or file than the request pinned
     */
    public function refusal(string $projectId, string $shotId, array $pin): ?array
    {
        $read = $this->reference($projectId, $shotId, is_string($pin['render_id'] ?? null) ? $pin['render_id'] : null, true);

        if ($read['blocked'] !== null) {
            return $read['blocked'];
        }

        return self::samePins((array) $read['reference'], $pin) ? null : ['code' => 'motion_reference_changed', 'message' => 'Shot '.$shotId.': Video tham chiếu chuyển động không còn đứng trên kế hoạch 3D, mô hình 3D và file mà lượt này ghim — không gửi.'];
    }

    /**
     * @param  array{models?: list<string>, plans?: list<string>}  $records  the records a strict read found changed (MotionReferenceStale::$records)
     * @return int how many 3D records were marked as needing an update again, after the transaction that first marked them was rolled back
     */
    public function markStale(array $records): int
    {
        return $this->approvals === null ? 0 : $this->approvals->markStale($records);
    }

    /**
     * @param  array<string, mixed>  $pin  the source_video a clip pinned
     * @return array{bytes: string, local_path: string} the bytes of its file, whose hash is the pinned one, and the local path of that file for ffprobe
     *
     * @throws \RuntimeException when the file is gone, outside the allowed disks or no longer the pinned bytes
     */
    public function pinnedBytes(array $pin): array
    {
        $disk = (string) ($pin['artifact']['disk'] ?? '');
        $path = (string) ($pin['artifact']['path'] ?? '');

        if (! in_array($disk, (array) config('video.veo.source_disks', ['video_artifacts']), true) || $path === '') {
            throw new \RuntimeException('Video tham chiếu chuyển động nằm ngoài các disk được phép — chưa có gì được gửi.');
        }

        $filesystem = $this->storage->disk($disk);

        if (! $filesystem->exists($path)) {
            throw new \RuntimeException('File Video tham chiếu chuyển động không còn trên đĩa — chưa có gì được gửi.');
        }

        $bytes = (string) $filesystem->get($path);

        if (! hash_equals((string) ($pin['artifact']['sha256'] ?? ''), hash('sha256', $bytes))) {
            throw new \RuntimeException('File Video tham chiếu chuyển động khác hash đã ghim — chưa có gì được gửi.');
        }

        return ['bytes' => $bytes, 'local_path' => $filesystem->path($path)];
    }

    /**
     * @return array{disk: string, path: string, sha256: string, bytes: int, mime: string}|string the file of the render on its disk with its hash read again, or missing / mismatch
     */
    private function file(VideoRender $render): array|string
    {
        $stored = (array) ($render->artifact_manifest['artifacts'][0] ?? []);
        $disk = is_string($stored['disk'] ?? null) && $stored['disk'] !== '' ? $stored['disk'] : (string) config('video.veo.disk');
        $path = (string) $render->artifact_path;

        if (! in_array($disk, (array) config('video.veo.source_disks', ['video_artifacts']), true)) {
            return 'missing';
        }

        $filesystem = $this->storage->disk($disk);
        $stream = $filesystem->exists($path) ? $filesystem->readStream($path) : null;

        if (! is_resource($stream)) {
            return 'missing';
        }

        $context = hash_init('sha256');
        $head = (string) fread($stream, 12);
        hash_update($context, $head);
        hash_update_stream($context, $stream);
        fclose($stream);
        $hash = hash_final($context);

        if (! hash_equals((string) $render->primary_artifact_hash, $hash)) {
            return 'mismatch';
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'sha256' => $hash,
            'bytes' => (int) $filesystem->size($path),
            'mime' => strlen($head) === 12 && substr($head, 4, 4) === 'ftyp' ? self::MIME : (string) ($stored['mime'] ?? 'application/octet-stream'),
        ];
    }

    /**
     * @return array{reference: null, blocked: array{code: string, message: string}}
     */
    private static function blocked(string $code, string $message): array
    {
        return ['reference' => null, 'blocked' => ['code' => $code, 'message' => $message]];
    }
}
