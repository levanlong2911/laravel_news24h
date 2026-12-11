<?php

namespace App\Services\Video;

use App\Models\VideoRender;
use App\Repositories\Interfaces\VideoRenderRepositoryInterface;
use App\Repositories\Interfaces\VideoShotRepositoryInterface;
use App\Video\Moto\MotoClipPlanBuilder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

final class RenderVideoService
{
    /** @var string a render of the scene clip route on a project whose clips are cut by shot: the scene id is the code of a shot of the approved shot plan */
    public const SHOT_CLIP = 'shot_clip';

    /** @var string a render of the scene clip route for a scene of the film cut */
    public const FILM_SEGMENT = 'film_segment';

    /** @var string a render or a choice of the scene clip routes on the earlier flow of scenes */
    public const SCENE_CLIP = 'scene_clip';

    public function __construct(
        private readonly MotoClipSourceService $sources,
        private readonly MotoClipSelectionService $selection,
        private readonly MotoClipRenderService $renders,
        private readonly ClipPromptWriterService $writer,
        private readonly MotoClipReviewFramesService $frames,
        private readonly VideoShotRepositoryInterface $videoShots,
        private readonly VideoRenderRepositoryInterface $videoRenders,
    ) {}

    /**
     * Du an cat clip theo shot: prompt, schema va quyet dinh duyet doc tu DB, theo workflow cua chu de trong
     * `video.clips.workflows`. Chu de nao co workflow o do thi chay luong nay tren chinh cac route clip; chua co thi chay luong cu.
     */
    public function usesShotClipFlow(string $projectId): bool
    {
        return $this->sources->supports($projectId);
    }

    /** @return bool whether the release of the project declares an execution policy for its clips, whose Render video screen works shot by shot; a policy it declares but this code cannot read still opens that screen, which then says why */
    public function usesClipExecution(string $projectId): bool
    {
        try {
            return $this->sources->execution($projectId) !== null;
        } catch (RuntimeException) {
            return true;
        }
    }

    /**
     * @return array{view: string, data: array<string, mixed>} the Render video screen of the project, shot by shot under an execution policy
     *
     * @throws RuntimeException for a project without clips by shot under an execution policy: the earlier screens of clips by shot and of scenes belong to the retired flow (the controller refuses such a project first)
     */
    public function page(string $projectId): array
    {
        if (! $this->usesShotClipFlow($projectId) || ! $this->usesClipExecution($projectId)) {
            throw new RuntimeException('Dự án không dựng clip theo shot với chính sách thực thi — màn Render video cũ thuộc luồng đã gỡ.');
        }

        return ['view' => 'video-projects.render-video', 'data' => ['id' => $projectId, 'motoClips' => $this->selection->panel($projectId)]];
    }

    /** @return array<string, mixed> the part of one shot on the Render video screen of a release with an execution policy, as MotoClipSelectionService::panel() reads it now */
    public function shotPanel(string $projectId, string $shotId): array
    {
        return $this->selection->panel($projectId, $shotId);
    }

    /**
     * @return array<string, mixed> what the screen "Tham chiếu 3D" shows of the clip of one shot, read for that shot alone (MotoClipSelectionService::motionReference())
     *
     * @throws RuntimeException when the release has no execution policy, no shot plan is approved, or the shot is not in it
     */
    public function motionReferenceClip(string $projectId, string $shotId): array
    {
        return $this->selection->motionReference($projectId, $shotId);
    }

    /**
     * @param  ?array{stage_id: string, content_hash: string}  $pageSource  the shot plan the page was drawn from (expected_source_stage, expected_source_hash)
     * @return ?string why that shot plan is not the approved one now, or why the approved one cannot be read; null when the page is still drawn from it
     */
    public function sourceProblem(string $projectId, ?array $pageSource): ?string
    {
        try {
            return MotoClipSourceService::sourceProblem($this->sources->source($projectId), $pageSource);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @param  string  $action  under an execution policy: settings, render, approve, reject, revoke, poll, prompt or prompt-approve; on the earlier screen: input, prompt or prompt-approve
     * @param  array<string, mixed>  $data  the validated form, each field as it was sent: a field the form did not send is absent, one it sent empty is null
     * @param  ?string  $actor  the id of the signed-in admin, null when nobody is signed in
     * @param  ?array{id: string, name: string}  $requester  who asked, for a prompt run
     * @param  bool  $execution  whether the action is one of the Render video screen of a release with an execution policy, shot by shot
     * @param  ?array{stage_id: string, content_hash: string}  $pageSource  the shot plan the page was drawn from, null when the form names none
     * @param  array{crop_at_ms: bool, images_sent: bool}  $sent  whether the crop form was sent (crop_at_ms filled) and whether the settings form showed the reference images (images_sent true)
     * @param  bool  $withShot  whether the answer carries the part of the shot (the page script sent the form)
     * @return array{ok: bool, status: int, message: string, panel: ?array<string, mixed>} the notice of the action; under an execution policy also the status it is answered with (409 for a save made from an older revision of the settings) and the part of the shot read again after it, null when the answer carries none: the page script did not ask for it, or the page was drawn from another approved shot plan, which takes the notice alone
     */
    public function action(string $projectId, string $shotId, string $action, array $data, ?string $actor, ?array $requester, bool $execution, ?array $pageSource, array $sent, bool $withShot): array
    {
        try {
            $message = match ($action) {
                'settings' => (function () use ($projectId, $shotId, $data, $actor, $pageSource, $sent): string {
                    if (($changed = MotoClipSourceService::sourceProblem($this->sources->source($projectId), $pageSource)) !== null) {
                        throw new RuntimeException($changed, MotoClipSourceService::CONFLICT);
                    }

                    $saved = $this->sources->saveSettings($projectId, $shotId, $this->clipSettingsChanges($this->sources->settings($projectId, $shotId), $data, $sent), (int) $data['expected_revision'], $actor, $pageSource, filter_var($data['confirm_layout_only'] ?? false, FILTER_VALIDATE_BOOLEAN));

                    return 'Đã lưu thiết lập clip của '.$shotId.' (revision '.$saved['revision'].') — chưa viết prompt, chưa render; clip đang dùng không đổi.';
                })(),
                'render' => (function () use ($projectId, $shotId, $data, $actor): string {
                    try {
                        [$render, $ok, $reason] = $this->renders->render($projectId, $shotId, [
                            'model_id' => (string) $data['model_id'],
                            'resolution' => (string) $data['resolution'],
                            'aspect_ratio' => (string) $data['aspect_ratio'],
                            'duration_seconds' => (int) $data['duration_seconds'],
                        ], (int) $data['expected_intent_version'], (string) $data['operation_id'], (string) $data['expected_clip_hash'], (int) $data['expected_settings'], $actor);
                    } catch (RuntimeException $e) {
                        throw new RuntimeException(match ($e->getMessage()) {
                            'shot_dispatch_conflict' => 'Clip đã thay đổi ở thao tác khác. Tải lại trang trước khi render.',
                            'shot_dispatch_operation_conflict' => 'Mã thao tác render đã được dùng cho một yêu cầu khác.',
                            'shot_dispatch_replay_missing' => 'Không còn tìm thấy lượt render của thao tác trước.',
                            default => $e->getMessage(),
                        }, 0, $e);
                    }

                    $local = $render->provider === MotoClipPlanBuilder::LOCAL;

                    return match (true) {
                        $reason === MotoClipRenderService::REPLAYED => 'Thao tác render này của '.$shotId.' đã được ghi trước đó — không gửi lại, không tạo lại. Lượt đó hiện: '.MotoClipSelectionService::technical($render)['label'].'; clip đang dùng không đổi.',
                        $reason === 'queued' && $local =>'Đã xếp hàng tạo clip Dynamic Crop của '.$shotId.' trên máy này — trang tự cập nhật khi xong; clip đang dùng không đổi.',
                        $reason === 'queued' => 'Đã xếp hàng gửi render '.$shotId.' — máy chạy nền (video:queue-supervisor) gửi tới provider, đóng trang vẫn chạy tiếp; clip đang dùng không đổi.',
                        $local && $ok => 'Đã tạo clip Dynamic Crop của '.$shotId.' trên máy này — xem, kiểm dải ảnh rồi duyệt; clip đang dùng không đổi.',
                        $local => throw new RuntimeException('Tạo clip trên máy này không thành công ('.$reason.'): '.($render->failure_message ?? 'xem lịch sử lượt render.')),
                        $ok => 'Đã gửi render '.$shotId.' — kết quả là một ứng viên mới, clip đang dùng không đổi; trang tự cập nhật khi xong.',
                        default => throw new RuntimeException('Render: '.$reason.' — '.($render->failure_message ?? 'xem lịch sử lượt render.')),
                    };
                })(),
                'approve' => (function () use ($projectId, $shotId, $data, $actor): string {
                    [, $result] = $this->selection->approve($projectId, $shotId, (string) $data['render_id'], (int) $data['expected_intent_version'], (string) $data['operation_id'], $actor, $data['review_key'] ?? null);

                    return $result === 'replayed' ? 'Thao tác duyệt này đã được ghi trước đó.' : 'Đã kiểm và duyệt clip của '.$shotId.' — đây là clip bàn giao cho Phase 11.';
                })(),
                'reject' => (function () use ($projectId, $shotId, $data, $actor): string {
                    $marks = trim((string) ($data['marks'] ?? '')) === '' ? [] : preg_split('/[\s,;]+/', trim((string) $data['marks']));

                    if (array_filter($marks, static fn (string $mark): bool => preg_match('/^\d{1,6}$/', $mark) !== 1) !== []) {
                        throw new RuntimeException('Mốc thời gian phải là số mili giây, cách nhau bằng dấu phẩy.');
                    }

                    [, $result] = $this->selection->reject($projectId, $shotId, (string) $data['render_id'], (string) $data['operation_id'], $actor, array_values((array) $data['faults']), $data['note'] ?? null, array_map('intval', $marks), $data['review_key'] ?? null);

                    return $result === 'replayed' ? 'Thao tác này đã được ghi trước đó.' : 'Đã ghi Không đạt cho lượt này của '.$shotId.' — clip đang dùng không đổi, không render lại.';
                })(),
                'revoke' => (function () use ($projectId, $shotId, $data, $actor): string {
                    [, $result] = $this->selection->revoke($projectId, $shotId, (string) $data['render_id'], (int) $data['expected_intent_version'], (string) $data['operation_id'], $actor, $data['note'] ?? null);

                    return $result === 'replayed' ? 'Thao tác này đã được ghi trước đó.' : 'Đã thu hồi clip đang dùng của '.$shotId.' — shot chưa có clip bàn giao cho Phase 11 tới khi duyệt một clip khác.';
                })(),
                'poll' => (function () use ($projectId, $data): string {
                    $owned = $this->selection->ownedRender($projectId, (string) $data['render_id']);

                    if ($owned->provider === MotoClipPlanBuilder::LOCAL) {
                        return 'Lượt này chạy trên máy này — không có provider để hỏi.';
                    }

                    [, $reason] = $this->renders->track((string) $owned->id);

                    return 'Đã hỏi provider một lần: '.$reason.' — không gửi lại request nào.';
                })(),
                'prompt' => (function () use ($projectId, $shotId, $data, $requester): string {
                    [$stage, $reason] = $this->writer->run($projectId, $shotId, (bool) ($data['regenerate'] ?? false), $data['operation_id'], $requester);

                    return match (true) {
                        $stage === null => throw new RuntimeException($reason),
                        $reason === 'queued', $reason === 'requeued' => 'Đã xếp hàng viết prompt video cho '.$shotId.' — máy chạy nền gọi AI.',
                        $reason === 'cached' => 'Đã có lượt viết prompt video cho đúng nguồn này — không gọi AI thêm. Bấm Viết lại nếu cần bản khác.',
                        default => 'Đã viết prompt video cho '.$shotId.'. Đọc rồi duyệt trước khi render.',
                    };
                })(),
                'prompt-approve' => (function () use ($projectId, $shotId, $data, $actor): string {
                    $this->writer->approve($projectId, $data['stage_id'], $actor, $shotId);

                    return 'Đã duyệt prompt video cho '.$shotId.' — chưa render.';
                })(),
            };

            return ['ok' => true, 'status' => 200, 'message' => $message, 'panel' => $withShot ? $this->selection->panel($projectId, $shotId) : null];
        } catch (RuntimeException $e) {
            $status = $action === 'settings' && $e->getCode() === MotoClipSourceService::CONFLICT ? 409 : 200;
            $notice = match (true) {
                ! $e instanceof ModelNotFoundException => $e->getMessage(),
                $e->getModel() === VideoRender::class => 'Không tìm thấy lượt render này trong dự án.',
                default => 'Không tìm thấy dữ liệu của thao tác này trong dự án — tải lại trang.',
            };
            $otherPlan = $status === 409 && $this->sourceProblem($projectId, $pageSource) !== null;

            return ['ok' => false, 'status' => $status, 'message' => $notice, 'panel' => $withShot && ! $otherPlan ? $this->selection->panel($projectId, $shotId) : null];
        }
    }

    /**
     * @param  array<string, mixed>  $data  the validated form of input: mode, include, and the revision and shot plan the page was drawn from (expected_revision, expected_source_stage, expected_source_hash)
     * @return array{ok: bool, status: int, message: string, panel: null} how a shot is rendered (input) on the Render video screen of a release with an execution policy, held to the revision and the shot plan the page was drawn from
     */
    public function saveInput(string $projectId, string $shotId, array $data): array
    {
        $answer = static fn (bool $ok, string $message): array => ['ok' => $ok, 'status' => 200, 'message' => $message, 'panel' => null];

        try {
            $this->sources->saveInput($projectId, $shotId, $data['mode'], (array) ($data['include'] ?? []), isset($data['expected_revision']) ? (int) $data['expected_revision'] : null,
                isset($data['expected_source_stage'], $data['expected_source_hash']) ? ['stage_id' => (string) $data['expected_source_stage'], 'content_hash' => (string) $data['expected_source_hash']] : null);

            return $answer(true, 'Đã lưu cách render của '.$shotId.': '.($data['mode'] === 'references' ? 'từ ảnh tham chiếu' : 'từ keyframe').' — chưa viết prompt, chưa render.');
        } catch (RuntimeException $e) {
            return $answer(false, $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $current  the settings of the shot as stored now
     * @param  array<string, mixed>  $data  the validated form, each field as it was sent
     * @param  array{crop_at_ms: bool, images_sent: bool}  $sent  whether the crop form was sent (crop_at_ms filled) and whether the settings form showed the reference images (images_sent true)
     * @return array<string, mixed> the fields of MotoClipSourceService::saveSettings() the form changes: the crop path when the crop form was sent (its first window the approved one, its end the window and mark a person set; a protected region saved before is kept), else the choices of the settings form, where a new way of moving or input takes the model, resolution and audio rule the policy gives, and a new model the resolution it gives unless a resolution was chosen with it; the reference images only when the form showed them; the motion reference render (source_3d_render_id) only when the form sent that field, empty clearing it
     */
    private function clipSettingsChanges(array $current, array $data, array $sent): array
    {
        if ($sent['crop_at_ms']) {
            $point = static fn (string $at, string $suffix): array => ['at_ms' => (int) $at, 'x' => (int) ($data['crop_x'.$suffix] ?? -1), 'y' => (int) ($data['crop_y'.$suffix] ?? -1), 'width' => (int) ($data['crop_w'.$suffix] ?? 0), 'height' => (int) ($data['crop_h'.$suffix] ?? 0)];

            return ['crop_plan' => ['path' => [$point('0', '0'), $point((string) $data['crop_at_ms'], '1')]] + (is_array($current['crop_plan']['protected'] ?? null) ? ['protected' => $current['crop_plan']['protected']] : [])];
        }

        $value = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $changes = [
            'motion_method' => $value('motion_method') ?? (string) $current['motion_method'],
            'input_mode' => $value('input_mode') ?? (string) $current['input_mode'],
            'model' => $value('model'),
            'resolution' => $value('resolution'),
            'audio_policy' => $value('audio_policy'),
        ];

        if ($changes['motion_method'] !== $current['motion_method'] || $changes['input_mode'] !== $current['input_mode']) {
            $changes = array_replace($changes, ['model' => null, 'resolution' => null, 'audio_policy' => $changes['motion_method'] !== $current['motion_method'] ? null : $changes['audio_policy']]);
        } elseif ($changes['model'] !== $current['model'] && $changes['resolution'] === $current['resolution']) {
            $changes['resolution'] = null;
        }

        if ($sent['images_sent']) {
            $changes['images'] = array_values(array_unique(array_map('strval', (array) ($data['images'] ?? []))));
        }

        if (array_key_exists('source_3d_render_id', $data)) {
            $changes['source_3d_render_id'] = $value('source_3d_render_id');
        }

        return $changes;
    }

    /**
     * @return ?array{strip: ?array<string, mixed>, error: ?string} the strip of review stills of one render of a shot of this project, or why the render has none; null when the project renders no clips by shot or the render is not of that shot
     *
     * @throws ModelNotFoundException when the render is not a clip of this project
     */
    public function review(string $projectId, string $shotId, string $renderId): ?array
    {
        if (! $this->usesShotClipFlow($projectId)) {
            return null;
        }

        $owned = $this->selection->ownedRender($projectId, $renderId);

        if ((string) $this->videoShots->findShotCodeOfRender($owned) !== $shotId) {
            return null;
        }

        try {
            $strip = $this->frames->strip($projectId, (string) $owned->id);
            $error = null;
        } catch (RuntimeException $e) {
            $strip = null;
            $error = $e->getMessage();
        }

        return ['strip' => $strip, 'error' => $error];
    }

    /** @return ?array<string, mixed> one still of a strip of a render of this project (disk, path, mime), as MotoClipReviewFramesService::still() gives it; null when the project renders no clips by shot, or the render, the strip or the still is not one of this project */
    public function still(string $projectId, string $renderId, string $key, int $index): ?array
    {
        if (! $this->usesShotClipFlow($projectId)) {
            return null;
        }

        try {
            return $this->frames->still($projectId, $renderId, $key, $index);
        } catch (ModelNotFoundException|RuntimeException) {
            return null;
        }
    }

    /**
     * @return array{disk: string, path: string} a stored video owned by a shot, session or design image of this project; reading is independent of the project's current release and shot selection. Motion references use their own endpoint.
     *
     * @throws ModelNotFoundException when the render is not one of this project
     */
    public function clipFile(string $projectId, string $renderId): array
    {
        $owned = $this->videoRenders->findOwnedLegacyVideoRenderOrFail($projectId, $renderId);

        return ['disk' => (string) config('video.veo.disk'), 'path' => (string) $owned->artifact_path];
    }
}
