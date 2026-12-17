<?php

declare(strict_types=1);

namespace App\Services\Video;

use App\Services\Video\ModelSheet\ModelSheetService;
use App\Enums\DesignImageStatus;
use App\Enums\PlanningStageName;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Models\VideoPlanningStage;
use App\Models\VideoReviewDecision;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Repositories\Interfaces\VideoDesignImageRepositoryInterface;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Repositories\Interfaces\VideoReviewDecisionRepositoryInterface;
use App\Video\Moto\MotoCharacterPlanner;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoKeyframePrompt;
use App\Video\Moto\MotoPipelineRelease;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class MotoKeyframeSourceService
{
    /** @var string the key of the project metadata that holds, by shot plan and shot, what a person chose for a keyframe */
    public const CHOICES = 'moto_keyframe_choices';

    /** @var string what a keyframe whose inputs are no longer the ones in use says */
    public const STALE = 'Nguồn đã đổi — cần kiểm lại';

    /** @var list<string> the four cells of a shot, in the order their images are sent */
    private const CELLS = ['identity', 'design', 'environment', 'continuity'];

    /** @var array<string, array{0: string, 1: string}> the name of each kind and the state of a source that is still in use */
    private const KINDS = [
        'identity' => ['Model sheet', 'Đã duyệt'],
        'design' => ['Reference master', 'Đã duyệt'],
        'environment' => ['Ảnh nền', 'Đã chọn ở Phase 5'],
        'continuity' => ['Keyframe trước', 'Đã duyệt'],
        'character' => ['Nhân vật', 'Đã duyệt'],
    ];

    /** @var array<string, array{0: string, 1: string, 2: string}> for each kind of image: its role, whether it is seen in the first frame or only supports it, and how the screen names the role */
    public const ROLES = [
        'identity' => ['identity', 'reference_only', 'Nhận diện và hình dáng tổng thể của xe'],
        'design' => ['part_geometry', 'reference_only', 'Hình học của các part được chỉ định'],
        'environment' => ['environment_lighting', 'first_frame', 'Môi trường và ánh sáng của khung'],
        'continuity' => ['continuity', 'first_frame', 'Giữ liên tục từ khung đầu của shot trước'],
        'character' => ['character_appearance', 'reference_only', 'Nhận diện và trang phục nhân vật theo ô của shot trên master — không buộc có mặt ở khung đầu'],
        self::EDIT_BASE => ['frame_to_edit', 'first_frame', 'Ảnh ứng viên cần sửa'],
    ];

    /** @var string the kind of the first image of an edit: the candidate a person chose to correct */
    public const EDIT_BASE = 'edit_base';

    /** @var string the render spec whose candidates each pin the prompt they were sent with and the decision that approved it, and are checked against that prompt, never against the one the shot uses now */
    public const SPEC_V2 = 'moto-keyframe-v2';

    /** @var array<string, bool> whether each file read in this round of checks still matched its hash, by artifact id */
    private array $files = [];

    /** @var array<string, ?string> what reading the file of each keyframe found in this round of checks, by artifact id */
    private array $outputs = [];

    /** @var array<string, array{source: ?array<string, mixed>, problem: ?string}> the identity master found for a character in this read, by character and whether the face is shown */
    private array $identities = [];

    /** @var array<string, VideoReviewDecision|false> the decision that holds each approved keyframe in this read, by image id; false when none does */
    private array $approvals = [];

    public function __construct(
        private readonly ShotSourceService $shots,
        private readonly ShotRenderPlanService $plans,
        private readonly ModelSheetService $sheets,
        private readonly PartsDetailService $references,
        private readonly LocationSourceService $locations,
        private readonly MotoCharacterReferenceService $characters,
        private readonly MotoKeyframeFramingService $framing,
        private readonly PromptSelectionReader $prompts,
        private readonly VideoProjectRepositoryInterface $projects,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoDesignImageRepositoryInterface $images,
        private readonly VideoArtifactRepositoryInterface $artifacts,
        private readonly VideoReviewDecisionRepositoryInterface $decisions,
    ) {}

    /**
     * @return array<string, mixed> everything a check of a keyframe reads: the approved shot plan with its stored shots, frame and image limit, the images in use now, the render row and keyframes of each shot and what a person chose
     *
     * @throws RuntimeException when no shot plan is approved or it no longer matches its approval
     */
    public function context(string $projectId): array
    {
        $this->files = [];
        $this->outputs = [];
        $this->identities = [];
        $this->approvals = [];

        return ModelSheetService::readOnce(function () use ($projectId): array {
            $approved = $this->shots->approvedSource($projectId);
            $stage = $this->stages->findStageForProjectOrFail($projectId, $approved['stage_id']);
            $metadata = PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null);
            $rows = $this->plans->forStage($projectId, (string) $stage->id);
            $shotOf = [];

            foreach ($rows as $shotId => $row) {
                $shotOf[(string) $row->id] = (string) $shotId;
            }

            $images = [];
            $current = [];
            $found = $rows === [] ? collect() : $this->images->findKeyframesForRenderScenes($projectId, array_keys($shotOf));

            foreach ($found as $image) {
                $shotId = $shotOf[(string) $image->render_scene_id];
                $images[$shotId][] = $image;

                if ($image->status === DesignImageStatus::APPROVED->value && $image->selected_artifact_id !== null) {
                    $current[$shotId] = $image;
                }
            }

            $sheet = $this->sheet($projectId);
            $reference = $this->masters($projectId);
            $plates = $this->plates($projectId);
            $ids = array_filter([$sheet['source']['artifact_id'] ?? null, ...array_keys($reference['masters']), ...array_column($plates, 'artifact_id')]);
            $stored = array_values((array) ($stage->output_json['derived']['shots'] ?? []));
            $people = MotoCharacterPlanner::planFor($stored, (array) ($metadata['context']['characters'] ?? []), MotoCharacterPlanner::settingsFor($stored), $this->projects->findMetadata($projectId));
            $project = $this->projects->findProjectOrFail($projectId);
            $framing = MotoKeyframeFramingService::policy($project, (string) ($metadata['context']['aspect_ratio'] ?? ''));

            return [
                'framing' => $framing,
                'frame_ratio' => (string) ($framing['master_aspect_ratio'] ?? $metadata['context']['aspect_ratio'] ?? ''),
                'spec_version' => (string) (MotoPipelineRelease::policy($project, 'keyframe')['spec_version'] ?? MotoKeyframeService::SPEC_VERSION),
                'edits' => MotoKeyframePrompt::inputFormatFor($project) === MotoContract::KEYFRAME_PROMPT_INPUT_V6,
                'part_names' => (array) ($metadata['context']['parts'] ?? []),
                'configurations' => array_column((array) ($metadata['context']['configurations'] ?? []), null, 'id'),
                'pinned_prompts' => $this->pinnedPrompts($projectId, $found->all()),
                'people' => $people,
                'people_cells' => array_column($people['cells'], null, 'id'),
                'people_images' => $this->characters->approvedMasterCells($projectId, $people),
                'people_descriptions' => (array) ($metadata['context']['characters'] ?? []),
                'people_settings' => MotoCharacterPlanner::settingsFor($stored),
                'people_shots' => $stored,
                'identity_masters' => MotoPipelineRelease::cinematic($this->projects->findProjectOrFail($projectId)),
                'project_id' => $projectId,
                'approved' => $approved,
                'stage' => $stage,
                'shots' => array_column((array) ($stage->output_json['derived']['shots'] ?? []), null, 'id'),
                'aspect_ratio' => (string) ($metadata['context']['aspect_ratio'] ?? ''),
                'limit' => (int) config('video.moto.shots.keyframe_reference_limit'),
                'sheet' => $sheet,
                'masters' => $reference['masters'],
                'part_masters' => $reference['part_masters'],
                'reference_problem' => $reference['problem'],
                'plates' => $plates,
                'rows' => $rows,
                'images' => $images,
                'current' => $current,
                'prompts' => $prompts = $this->prompts->selected($projectId, (string) $stage->id, PlanningStageName::KEYFRAME_PROMPT),
                'prompt_contracts' => array_map(static fn (VideoPlanningStage $run): array => ['inputs' => $run->input_json['source']['inputs'] ?? null, 'framing' => $run->input_json['source']['framing'] ?? null],
                    $prompts === [] ? [] : $this->stages->findStagesForProject($projectId, array_column($prompts, 'stage_id'))->keyBy('id')->all()),
                'edit_prompts' => $this->prompts->editSelected($projectId, (string) $stage->id),
                'choices' => (array) ($this->projects->findMetadata($projectId)[self::CHOICES][(string) $stage->id] ?? []),
                'artifacts' => $this->artifacts->findOwnedArtifactsByIds($projectId, $ids)->keyBy('id')->all(),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $context  what context() returned
     * @param  array<string, mixed>  $shot  a stored shot
     * @param  bool  $deep  read and hash every file, not only see that it is there
     * @param  bool  $keyframe  whether the images are for the keyframe of the shot: a part master a person left out on the Keyframes screen is left out of a keyframe only, and a clip made from reference images keeps it until that screen leaves it out itself
     * @return array{cards: list<array<string, mixed>>, slots: list<array<string, mixed>>, sources: list<array<string, mixed>>, problems: list<string>} the whole images of the shot, each with theother images a person may put in its place: the approved model sheet for every shot, the others as its reference needs ask; the same cards in the four cells of the screen, a cell with no image empty and sending nothing; the manifest they send in order, and why the shot cannot render
     */
    public function cards(array $context, array $shot, bool $deep = false, bool $keyframe = true): array
    {
        $film = \App\Video\Moto\MotoShotFilmSource::isShot($shot);
        $allNeeds = $film ? \App\Video\Moto\MotoShotFilmSource::needs($shot) : (array) $shot['reference_needs'];

        if ($film && $keyframe) {
            $openingBackground = $shot['uses'][0]['background'] ?? null;
            $allNeeds = array_values(array_filter($allNeeds, static fn (array $need): bool => $need['kind'] !== 'environment' || $need['target'] === $openingBackground));
        }

        $needs = collect($allNeeds)->groupBy('kind');
        $choice = (array) ($context['choices'][$shot['id']]['sources'] ?? []);

        if (! $keyframe) {
            unset($choice['design_off']);
        }
        $planned = $needs->has('environment');
        $places = $film ? array_values(array_filter([$shot['location']])) : array_values(array_map('strval', (array) ($shot['places'] ?? [])));
        $cards = [
            ...($needs->has('identity') || (! $film && $context['sheet']['source'] !== null) ? [$this->identityCard($context, $needs->get('identity', collect())->all())] : []),
            ...$this->designCards($context, $shot, $needs->get('design', collect())->all(), $choice),
            ...($film && $planned
                ? array_map(fn (array $need): array => $this->environmentCard($context, [$need], $keyframe ? $choice : [], true, $places), $needs->get('environment')->all())
                : ($planned || is_string($choice['environment'] ?? null) ? [$this->environmentCard($context, $needs->get('environment', collect())->all(), $choice, $planned, $places)] : [])),
            ...array_map(fn (array $need): array => $this->continuityCard($context, $need, $deep), $needs->get('continuity', collect())->all()),
            ...$this->characterCards($context, $shot, $keyframe),
        ];
        $sources = [];
        $problems = [];

        foreach ($cards as $index => $card) {
            $cards[$index]['problem'] ??= $card['source'] === null ? null : $this->fileProblem($context, (string) $card['source']['artifact_id'], (string) $card['source']['sha256'], $deep);

            if ($cards[$index]['problem'] !== null) {
                $problems[] = $card['name'].': '.$cards[$index]['problem'];

                continue;
            }

            if (($card['left_out'] ?? false) || in_array($card['source']['artifact_id'], array_column($sources, 'artifact_id'), true)) {
                continue;
            }

            $sources[] = ['position' => count($sources), 'artifact_id' => (string) $card['source']['artifact_id'], 'candidate_id' => array_key_exists('candidate_id', $card['source']) ? $card['source']['candidate_id'] : (string) $card['source']['image_id'], 'sha256' => (string) $card['source']['sha256'], 'kind' => $card['kind'], 'target' => $card['target'], 'image_code' => (string) $card['source']['code'],
                'role' => self::ROLES[$card['kind']][0], 'usage' => self::ROLES[$card['kind']][1], 'chosen' => $card['chosen']]
                + ($card['kind'] === 'design' ? ['parts' => $card['parts']] : [])
                + ($card['kind'] === 'environment' ? ['title' => (string) ($card['source']['name'] ?? '')] : [])
                + ($card['kind'] === 'continuity' ? ['shot' => $card['target'], 'image_id' => (string) $card['source']['image_id'], 'decision_id' => $card['source']['decision_id']] : [])
                + ($card['kind'] === 'character' ? array_intersect_key($card['source'], array_flip(['cell_id', 'cell_code', 'cell_row', 'cell_column', 'character', 'view', 'reference_mode', 'items', 'protection_source', 'master_cells', 'fingerprint', 'master_artifact_id', 'master_sha256', 'decision_id'])) : []);
        }

        if ($cards === []) {
            $problems[] = 'Shot không có nhu cầu ảnh tham chiếu — không có ảnh đầu vào để gửi.';
        }

        $kept = array_values(array_filter($cards, static fn (array $card): bool => ! ($card['left_out'] ?? false)));
        $wanted = array_unique(array_filter(array_map(static fn (array $card): ?string => $card['source']['artifact_id'] ?? null, $kept)));

        if (count($wanted) > $context['limit']) {
            $problems[] = 'Shot cần '.count($wanted).' ảnh, vượt giới hạn '.$context['limit'].': '.implode(', ', array_map(static fn (array $card): string => $card['name'], $kept)).' — bỏ bớt một Reference master ở cột References.';
        }

        $slots = [];

        foreach (self::CELLS as $kind) {
            $ofKind = array_values(array_filter($cards, static fn (array $card): bool => $card['kind'] === $kind || ($kind === 'continuity' && $card['kind'] === 'character')));
            $name = $kind === 'continuity' ? ['name' => self::KINDS['continuity'][0].' / '.self::KINDS['character'][0]] : [];
            $open = $kind === 'environment' && ! $planned ? ['detail' => 'Kế hoạch shot không khai ảnh nền — chọn một ảnh nền đã chọn ở Phase 5 để gửi'] : [];
            $slots = [...$slots, ...($ofKind === [] ? [['empty' => true] + $name + $open + $this->card($kind, null, [], [], null, null, $open === [] ? [] : $this->plateOptions($context, null, $places))] : $ofKind)];
        }

        return ['cards' => $cards, 'slots' => $slots, 'sources' => $sources, 'problems' => $problems];
    }

    /**
     * @param  array<string, mixed>  $context  what context() returned
     * @param  array<string, string|null>  $seen  what this round of checks already found, by image id
     * @return ?string why the image was made from what is no longer in use: another approved shot plan or prompt, or an input image that is no longer approved or chosen, down the whole chain of keyframes it follows; null while all of it still stands
     */
    public function imageProblem(array $context, VideoDesignImage $image, bool $deep = false, array &$seen = []): ?string
    {
        $id = (string) $image->id;

        if (array_key_exists($id, $seen)) {
            return $seen[$id];
        }

        $seen[$id] = null;
        $spec = (array) $image->prompt_spec_json;
        $shot = $context['shots'][$spec['shot_id'] ?? ''] ?? null;
        $problem = null;

        if (($spec['source_token'] ?? null) != $context['approved']['token']) {
            $problem = 'kế hoạch shot đã đổi so với lúc render';
        } elseif ($shot !== null && ($spec['spec_version'] ?? null) === self::SPEC_V2) {
            $problem = self::pinnedPromptProblem($context, $spec);
        } elseif ($shot === null || ($context['prompts'][$spec['shot_id']]['text'] ?? null) !== ($spec['prompt'] ?? null)
            || ($context['prompts'][$spec['shot_id']]['stage_id'] ?? null) !== ($spec['prompt_source']['stage_id'] ?? null)) {
            $problem = 'prompt ảnh đã duyệt của shot không còn là prompt đã gửi';
        }

        if ($problem === null) {
            foreach ((array) ($spec['sources'] ?? []) as $entry) {
                $problem = $this->entryProblem($context, (array) $entry, $deep, $seen);

                if ($problem !== null) {
                    break;
                }
            }
        }

        return $seen[$id] = $problem === null ? null : self::STALE.' ('.$problem.')';
    }

    /**
     * @param  array<string, mixed>  $context  what context() returned
     * @param  array<string, string|null>  $seen  what this round of checks already found, by image id
     * @return ?string why an approved keyframe cannot be used by what follows it: its own file is read and found damaged, or it was made from what is no longer in use; null while it stands
     */
    public function keyframeProblem(array $context, VideoDesignImage $image, bool $deep = true, array &$seen = []): ?string
    {
        return $this->frameProblem($image) ?? $this->imageProblem($context, $image, $deep, $seen);
    }

    /**
     * @return ?string why the files of an approved keyframe cannot be used: its rendered file is gone, changed, unreadable or not the size asked for, or, for a keyframe rendered under a framing, the approval names no delivery image or that image no longer stands for the rendered file; every file is read and hashed. Null while they stand
     */
    public function frameProblem(VideoDesignImage $image): ?string
    {
        $frame = $this->frameOf($image);

        if ($frame === null) {
            return 'Keyframe không còn ảnh đã chọn';
        }

        $spec = (array) $image->prompt_spec_json;
        $problem = $this->outputProblem($frame['master'], $spec, true);

        if ($problem === null && $frame['framed']) {
            $problem = $frame['delivery'] === null ? 'Bộ keyframe đã duyệt không ghi ảnh video nào' : $this->framing->problem($frame['delivery'], $frame['master'], (array) $spec['framing'], true);
        }

        return $problem;
    }

    /**
     * @param  array<string, mixed>  $context  what context() returned
     * @return ?array{image: VideoDesignImage, master: VideoArtifact, delivery: ?VideoArtifact, handoff: ?VideoArtifact, framed: bool, approval: ?array{decision_id: string, reviewer_id: ?string, at: ?string}, source_token: array<string, mixed>} the keyframe set approved for the shot now, which every later step reads: the file the image model rendered, the image cut from it for the video when the keyframe was rendered under a framing, the one of the two handed on (the delivery image under a framing, else the rendered file; null when the approval names no delivery image), the decision that approved the set, and the shot plan it was made from. Null when the shot has no approved keyframe. Whether the set still holds is keyframeProblem()
     */
    public function approvedFrame(array $context, string $shotId): ?array
    {
        $image = $context['current'][$shotId] ?? null;

        return $image === null ? null : $this->frameOf($image);
    }

    /** @return ?array<string, mixed> approvedFrame() of an approved keyframe, null when its file in use is not among its artifacts */
    private function frameOf(VideoDesignImage $image): ?array
    {
        $master = $image->artifacts->firstWhere('id', (string) $image->selected_artifact_id);

        if ($master === null) {
            return null;
        }

        $spec = (array) $image->prompt_spec_json;
        $decision = ($this->approvals[(string) $image->id] ??= $this->framing->approval($image) ?? false) ?: null;
        $framed = is_array($spec['framing'] ?? null);
        $named = $framed ? ($decision?->metadata_json['delivery'] ?? null) : null;
        $delivery = is_array($named) ? $image->artifacts->first(static fn (VideoArtifact $artifact): bool => (string) $artifact->id === ($named['artifact_id'] ?? null) && (string) $artifact->sha256 === ($named['sha256'] ?? null)) : null;

        return [
            'image' => $image,
            'master' => $master,
            'delivery' => $delivery,
            'handoff' => $framed ? $delivery : $master,
            'framed' => $framed,
            'approval' => $decision === null ? null : ['decision_id' => (string) $decision->id, 'reviewer_id' => $decision->reviewer_id === null ? null : (string) $decision->reviewer_id, 'at' => $decision->created_at?->toIso8601String()],
            'source_token' => (array) ($spec['source_token'] ?? []),
        ];
    }

    /**
     * @param  list<VideoDesignImage>  $images  every keyframe of the approved shot plan
     * @return array<string, array{text: string, decisions: list<string>}> for every prompt run a candidate of the second render spec pinned: the prompt it wrote, word for word, and the decisions that approved it
     */
    private function pinnedPrompts(string $projectId, array $images): array
    {
        $ids = [];

        foreach ($images as $image) {
            $spec = (array) $image->prompt_spec_json;

            if (($spec['spec_version'] ?? null) === self::SPEC_V2 && is_string($spec['prompt_source']['stage_id'] ?? null)) {
                $ids[$spec['prompt_source']['stage_id']] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $decisions = $this->decisions->findApprovedIdsGroupedByEntity($projectId, [KeyframePromptWriterService::ENTITY_TYPE, KeyframePromptWriterService::EDIT_ENTITY_TYPE], array_keys($ids));
        $pinned = [];

        foreach ($this->stages->findSucceededStagesOfKind($projectId, PlanningStageName::KEYFRAME_PROMPT, array_keys($ids)) as $stage) {
            $pinned[(string) $stage->id] = [
                'text' => (string) ($stage->output_json['derived']['image_prompt'] ?? ''),
                'decisions' => array_values(array_map('strval', ($decisions->get((string) $stage->id) ?? collect())->pluck('id')->all())),
            ];
        }

        return $pinned;
    }

    /**
     * @param  array<string, mixed>  $context  what context() returned
     * @param  array<string, mixed>  $spec  the render spec of a candidate of the second render spec
     * @return ?string why the prompt the candidate was sent with no longer stands: its run is gone or wrote other words, or the decision that approved it is gone; the prompt the shot uses now is not asked, so writing or approving another one takes no candidate out of use
     */
    private static function pinnedPromptProblem(array $context, array $spec): ?string
    {
        $pinned = $context['pinned_prompts'][$spec['prompt_source']['stage_id'] ?? ''] ?? null;

        return $pinned !== null && $pinned['text'] !== '' && $pinned['text'] === ($spec['prompt'] ?? null) && in_array($spec['prompt_source']['decision_id'] ?? null, $pinned['decisions'], true)
            ? null
            : 'prompt mà ảnh này đã ghim không còn hoặc không còn quyết định duyệt';
    }

    /**
     * @param  array<string, mixed>  $spec  the render spec of the keyframe
     * @return ?string why the file of a keyframe cannot be used: it is gone, its bytes are not the ones stored, it cannot be read as an image or it is not the size asked for; $deep reads the file, once for each artifact in a round of checks, otherwise only the size in the database is compared
     */
    public function outputProblem(VideoArtifact $artifact, array $spec, bool $deep): ?string
    {
        $id = (string) $artifact->id;

        if ($deep && array_key_exists($id, $this->outputs)) {
            return $this->outputs[$id];
        }

        $problem = $this->readOutput($artifact, $spec, $deep);

        if ($deep) {
            $this->outputs[$id] = $problem;
        }

        return $problem;
    }

    /** @param  array<string, mixed>  $spec */
    private function readOutput(VideoArtifact $artifact, array $spec, bool $deep): ?string
    {
        $disk = Storage::disk((string) $artifact->storage_disk);

        if (! $disk->exists((string) $artifact->storage_path)) {
            return 'File ảnh không còn';
        }

        $width = (int) $artifact->width;
        $height = (int) $artifact->height;

        if ($deep) {
            $bytes = (string) $disk->get((string) $artifact->storage_path);

            if (! hash_equals((string) $artifact->sha256, hash('sha256', $bytes))) {
                return 'File ảnh đã bị đổi';
            }

            $read = @getimagesizefromstring($bytes) ?: [];

            if ($read === []) {
                return 'File không đọc được thành ảnh';
            }

            [$width, $height] = [(int) $read[0], (int) $read[1]];
        }

        if (($spec['provider'] ?? null) === 'gemini') {
            [$across, $down] = array_map('intval', explode(':', (string) ($spec['aspect_ratio'] ?? '')) + [1 => 0]);
            $wanted = $across > 0 && $down > 0 ? $across / $down : 0.0;

            if (! ($wanted > 0 && $height > 0 && abs($width / $height - $wanted) / $wanted <= GeminiImageClient::ASPECT_TOLERANCE)) {
                return 'Ảnh lệch khung: '.$width.'x'.$height.', yêu cầu '.($spec['aspect_ratio'] ?? '—');
            }
        } elseif ($width.'x'.$height !== (string) ($spec['size'] ?? '')) {
            return 'Ảnh sai kích thước: '.$width.'x'.$height.', yêu cầu '.($spec['size'] ?? '—');
        }

        $framing = $spec['framing'] ?? null;

        return is_array($framing) && MotoKeyframeFramingService::defaultRectangle($width, $height, $framing) === null
            ? 'Ảnh gốc '.$width.'x'.$height.' không đủ tạo ảnh video '.$framing['delivery_width'].'x'.$framing['delivery_height'].' mà không phóng lớn'
            : null;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $entry  a line of the manifest of a keyframe
     * @param  array<string, string|null>  $seen
     */
    private function entryProblem(array $context, array $entry, bool $deep, array &$seen): ?string
    {
        $artifactId = (string) ($entry['artifact_id'] ?? '');
        $sha = (string) ($entry['sha256'] ?? '');
        $kind = (string) ($entry['kind'] ?? '');

        if ($kind === 'continuity') {
            $target = (string) ($entry['shot'] ?? '');
            $image = $context['current'][$target] ?? null;
            $artifact = $image === null ? null : ($this->frameOf($image)['handoff'] ?? null);

            if ($artifact === null || (string) $artifact->id !== $artifactId) {
                return "keyframe của {$target} đã bị thay hoặc thu hồi";
            }

            if ((string) $artifact->sha256 !== $sha) {
                return "keyframe của {$target} không còn đúng ảnh đã dùng";
            }

            return $this->keyframeProblem($context, $image, $deep, $seen) === null ? null : "keyframe của {$target} có file lỗi hoặc dùng nguồn cũ";
        }

        if ($kind === self::EDIT_BASE) {
            $base = collect($context['images'][$entry['shot'] ?? ''] ?? [])->first(static fn (VideoDesignImage $image): bool => (string) $image->id === ($entry['image_id'] ?? null));
            $artifact = $base?->artifacts->firstWhere('id', $artifactId);

            if ($artifact === null || $artifact->role === MotoKeyframeFramingService::DELIVERY_ROLE || (string) $artifact->sha256 !== $sha) {
                return 'ảnh gốc để sửa không còn đúng ảnh đã dùng';
            }

            return $this->imageProblem($context, $base, $deep, $seen) === null ? $this->fileProblem($context, $artifactId, $sha, $deep) : 'ảnh gốc để sửa dùng nguồn cũ';
        }

        if ($kind === 'character') {
            if (($entry['reference_mode'] ?? null) === 'identity_master') {
                $character = (string) ($entry['character'] ?? '');
                $face = ($entry['view'] ?? null) === 'face_visible';
                $found = $this->identities[$character.'|'.(int) $face] ??= $this->characters->identityMaster((string) $context['project_id'], $character, $context['people_descriptions'][$character] ?? null, (array) $context['people_settings'], $face);
                $master = $found['source'];

                if ($master === null || $master['master_artifact_id'] !== $artifactId || $master['master_sha256'] !== $sha || ($master['identity_fingerprint'] ?? null) !== ($entry['fingerprint'] ?? null) || ($master['decision_id'] ?? null) !== ($entry['decision_id'] ?? null)) {
                    return 'Master nhận diện của '.$character.' đã đổi hoặc bị thu hồi';
                }

                return $this->fileProblem($context, $artifactId, $sha, $deep);
            }

            $image = $context['people_images'][$entry['cell_id'] ?? ''] ?? null;

            if ($image === null || $image['master_artifact_id'] !== $artifactId || $image['master_sha256'] !== $sha || $image['fingerprint'] !== ($entry['fingerprint'] ?? null)
                || $image['master_artifact_id'] !== ($entry['master_artifact_id'] ?? null) || $image['master_sha256'] !== ($entry['master_sha256'] ?? null)) {
                return 'ảnh nhân vật '.($entry['cell_code'] ?? '').' đã bị thay hoặc thu hồi';
            }

            return $this->fileProblem($context, $artifactId, $sha, $deep);
        }

        $problem = match ($kind) {
            'identity' => ($context['sheet']['source']['artifact_id'] ?? null) === $artifactId && ($context['sheet']['source']['sha256'] ?? null) === $sha ? null : 'model sheet đang duyệt đã đổi',
            'design' => isset($context['masters'][$artifactId]) && $context['masters'][$artifactId]['sha256'] === $sha && array_diff((array) ($entry['parts'] ?? []), $context['masters'][$artifactId]['parts']) === [] ? null : 'Reference master không còn hiệu lực',
            'environment' => collect($context['plates'])->contains(static fn (array $plate): bool => $plate['artifact_id'] === $artifactId && $plate['sha256'] === $sha) ? null : 'ảnh nền không còn trong lựa chọn Phase 5',
            default => 'ảnh đầu vào không rõ loại',
        };

        return $problem ?? $this->fileProblem($context, $artifactId, $sha, $deep);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return ?string why the file of the artifact cannot be sent: it is not of the project, its hash differs or it is gone; with $deep the file itself is read and hashed, once for each artifact in a round of checks
     */
    private function fileProblem(array $context, string $artifactId, string $sha, bool $deep): ?string
    {
        $artifact = $context['artifacts'][$artifactId] ?? $this->artifacts->findOwnedArtifact($context['project_id'], $artifactId);

        if ($artifact === null) {
            return 'ảnh không thuộc dự án';
        }

        if ((string) $artifact->sha256 !== $sha) {
            return 'hash ảnh trong DB đã lệch';
        }

        $disk = Storage::disk((string) $artifact->storage_disk);

        if (! $disk->exists((string) $artifact->storage_path)) {
            return 'file ảnh không còn';
        }

        if (! $deep) {
            return null;
        }

        $this->files[$artifactId] ??= hash_equals($sha, hash('sha256', (string) $disk->get((string) $artifact->storage_path)));

        return $this->files[$artifactId] ? null : 'file ảnh đã bị đổi';
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $needs
     * @return array<string, mixed>
     */
    private function identityCard(array $context, array $needs): array
    {
        return $this->card('identity', null, [], $needs, $context['sheet']['source'], $context['sheet']['problem'], []);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $shot  a stored shot
     * @param  list<array<string, mixed>>  $needs  the design needs the shot names, read for their purpose only
     * @param  array<string, mixed>  $choice
     * @return list<array<string, mixed>> for the parts in the frame of the shot, one card for each master that answers some of them, and one without an image for the parts none answers; each card says how every part of it stands in the shot, and a master a person left out of this shot is shown and not sent
     */
    private function designCards(array $context, array $shot, array $needs, array $choice): array
    {
        $chosen = is_array($choice['design'] ?? null) ? array_values($choice['design']) : null;
        $byMaster = [];
        $missing = [];
        $shown = [];

        $items = \App\Video\Moto\MotoShotFilmSource::isShot($shot)
            ? array_map(static fn (string $id): array => ['part' => $id, 'presentation' => $shot['states']['before']['placements']['part:'.$id]['relation'] ?? 'not_stated'], \App\Video\Moto\MotoShotFilmSource::parts($shot))
            : (array) ($shot['parts'] ?? []);

        foreach ($items as $item) {
            if (is_string($item['part'] ?? null)) {
                $shown[$item['part']] ??= (string) ($item['presentation'] ?? '');
            }
        }

        foreach (array_keys($shown) as $part) {
            $master = $chosen === null
                ? ($context['part_masters'][$part] ?? null)
                : collect($chosen)->first(static fn (string $id): bool => in_array($part, $context['masters'][$id]['parts'] ?? [], true));

            if ($master === null) {
                $missing[] = (string) $part;
            } else {
                $byMaster[$master][] = (string) $part;
            }
        }

        $partsOf = static fn (array $parts): array => array_values(array_filter($needs, static fn (array $need): bool => in_array($need['target'], $parts, true)));
        $shownAs = static fn (array $parts): array => ['presentations' => array_intersect_key($shown, array_flip($parts))];
        $cards = [];

        foreach ($byMaster as $artifactId => $parts) {
            $card = $this->card('design', null, $parts, $partsOf($parts), array_intersect_key($context['masters'][$artifactId], array_flip(['image_id', 'artifact_id', 'sha256', 'code'])), null, $this->masterOptions($context, $parts, (string) $artifactId)) + $shownAs($parts)
                + ['left_out' => in_array((string) $artifactId, array_map('strval', (array) ($choice['design_off'] ?? [])), true)];
            $cards[] = $chosen === null ? $card : array_replace($card, ['chosen' => 'person', 'reset' => 'Về master mặc định']);
        }

        if ($missing !== []) {
            $problem = $context['reference_problem'] ?? 'chưa có Reference master đã duyệt chứa '.implode(', ', $missing);
            $cards[] = $this->card('design', null, $missing, $partsOf($missing), null, $problem, $this->masterOptions($context, $missing, null)) + $shownAs($missing);
        }

        return $cards;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<string>  $parts
     * @return list<array{artifact_id: string, code: string}> the other approved masters that still answer every part
     */
    private function masterOptions(array $context, array $parts, ?string $current): array
    {
        $options = [];

        foreach ($context['masters'] as $artifactId => $master) {
            if ((string) $artifactId !== $current && array_diff($parts, $master['parts']) === []) {
                $options[] = ['artifact_id' => (string) $artifactId, 'code' => $master['code']];
            }
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $needs
     * @param  array<string, mixed>  $choice
     * @param  bool  $planned  whether the shot plan asks for a background; one a person chose for a shot that asks for none is sent the same way
     * @param  list<string>  $places  the places of the shot
     * @return array<string, mixed> the background the shot sends, with its id, name, place and light, and whether a person chose it
     */
    private function environmentCard(array $context, array $needs, array $choice, bool $planned, array $places): array
    {
        $target = $needs[0]['target'] ?? null;
        $chosen = is_string($choice['environment'] ?? null) ? $choice['environment'] : null;
        $problem = null;

        if ($chosen !== null) {
            $background = collect($context['plates'])->search(static fn (array $plate): bool => $plate['artifact_id'] === $chosen);
            $source = $background === false ? null : $context['plates'][$background];
            $target = $background === false ? $target : $background;
            $problem = $source === null ? 'ảnh nền đã chọn cho lượt này không còn trong lựa chọn Phase 5' : null;
        } elseif ($target === null) {
            $source = null;
            $problem = 'Chờ nền bổ sung — chọn một ảnh nền đã chọn ở Phase 5';
        } else {
            $source = $context['plates'][$target] ?? null;
            $problem = $source === null ? "{$target} chưa có ảnh nền đã chọn ở Phase 5" : null;
        }

        $card = $this->card('environment', is_string($target) ? $target : null, [], $needs, $source, $problem, $this->plateOptions($context, $source['artifact_id'] ?? null, $places));
        $about = $source === null ? [] : [self::plateLabel((string) $target, $source)];

        if (! $planned) {
            $about[] = 'Kế hoạch shot không khai ảnh nền — ảnh này do người chọn trên màn Keyframe';
        }

        return ['detail' => $about === [] ? null : implode(' · ', $about)] + array_replace($card, $chosen === null ? [] : [
            'chosen' => 'person',
            'reset' => $planned ? 'Về ảnh nền của kế hoạch shot' : 'Bỏ ảnh nền bổ sung',
        ]);
    }

    /** @param  array<string, mixed>  $plate */
    private static function plateLabel(string $background, array $plate): string
    {
        return implode(' · ', array_filter([$background, (string) ($plate['name'] ?? ''), (string) ($plate['location'] ?? ''), (string) ($plate['light'] ?? '')], static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<string>  $places  the places of the shot, whose backgrounds come first
     * @return list<array{artifact_id: string, code: string}> every background chosen at Phase 5 but the one shown, those of the places of the shot first, each with its id, name, place and light
     */
    private function plateOptions(array $context, ?string $current, array $places = []): array
    {
        $options = [];

        foreach ($context['plates'] as $background => $plate) {
            if ($plate['artifact_id'] !== $current) {
                $options[] = ['artifact_id' => $plate['artifact_id'], 'code' => self::plateLabel((string) $background, $plate), 'here' => in_array($plate['location'] ?? null, $places, true)];
            }
        }

        usort($options, static fn (array $a, array $b): int => (int) $b['here'] <=> (int) $a['here']);

        return $options;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $need
     * @return array<string, mixed>
     */
    private function continuityCard(array $context, array $need, bool $deep): array
    {
        $target = (string) $need['target'];
        $image = $context['current'][$target] ?? null;

        if ($image === null) {
            return $this->card('continuity', $target, [], [$need], null, "Chờ keyframe đã duyệt của {$target}", []);
        }

        $frame = $this->frameOf($image);
        $artifact = $frame['handoff'] ?? null;
        $seen = [];

        if ($artifact === null || $this->keyframeProblem($context, $image, $deep, $seen) !== null) {
            return $this->card('continuity', $target, [], [$need], null, "Keyframe của {$target}: ".self::STALE, []);
        }

        $decision = $this->decisions->findLatestApprovedIdForEntity($context['project_id'], DesignImageStore::SCENE_KEYFRAME_TYPE, (string) $frame['master']->id);

        return $this->card('continuity', $target, [], [$need], ['image_id' => (string) $image->id, 'artifact_id' => (string) $artifact->id, 'sha256' => (string) $artifact->sha256, 'code' => (string) $image->image_code, 'decision_id' => $decision === null ? null : (string) $decision], null, []);
    }

    /**
     * @param  array<string, mixed>  $context  what context() returned
     * @param  array<string, mixed>  $shot  a stored shot
     * @param  array{cards: list<array<string, mixed>>, sources: list<array<string, mixed>>}  $built  cards() of the shot
     * @param  list<string>  $references  the artifacts of the reference images the person keeps for this edit
     * @return array{sources: list<array<string, mixed>>, problems: list<string>} the manifest of an edit of a candidate: the candidate first, then the kept reference images of the shot in their order, every position counted again; and why it cannot be sent — the candidate was made from what is no longer in use or its file fails, a kept image is no reference of the shot, or the set is over the limit of the image model. No image is ever left out by code
     */
    public function editSources(array $context, array $shot, VideoDesignImage $base, array $built, array $references, bool $deep = false): array
    {
        $master = MotoKeyframeFramingService::master($base);
        $problems = [];

        if ($master === null || (string) ($base->prompt_spec_json['shot_id'] ?? '') !== (string) $shot['id']) {
            return ['sources' => [], 'problems' => ['Ảnh cần sửa không phải ứng viên của shot này.']];
        }

        $stale = $this->imageProblem($context, $base, $deep) ?? $this->outputProblem($master, (array) $base->prompt_spec_json, $deep);

        if ($stale !== null) {
            $problems[] = 'Ảnh cần sửa: '.$stale;
        }

        $offered = array_column($built['sources'], null, 'artifact_id');
        $unknown = array_values(array_diff($references, array_keys($offered)));

        if ($unknown !== []) {
            $problems[] = 'Ảnh tham chiếu không thuộc bộ nguồn của shot: '.implode(', ', $unknown).'.';
        }

        $sources = [[
            'position' => 0,
            'artifact_id' => (string) $master->id,
            'candidate_id' => (string) $base->id,
            'sha256' => (string) $master->sha256,
            'kind' => self::EDIT_BASE,
            'target' => (string) $shot['id'],
            'image_code' => (string) $base->image_code,
            'role' => self::ROLES[self::EDIT_BASE][0],
            'usage' => self::ROLES[self::EDIT_BASE][1],
            'chosen' => 'person',
            'shot' => (string) $shot['id'],
            'image_id' => (string) $base->id,
        ]];

        foreach ($built['sources'] as $source) {
            if (in_array($source['artifact_id'], $references, true)) {
                $sources[] = ['position' => count($sources)] + $source;
            }
        }

        if (count($sources) > $context['limit']) {
            $problems[] = 'Bộ ảnh sửa gồm '.count($sources).' ảnh (ảnh cần sửa và '.(count($sources) - 1).' ảnh tham chiếu), vượt giới hạn '.$context['limit'].' của model ảnh — bỏ bớt ảnh tham chiếu trong yêu cầu sửa.';
        }

        return ['sources' => $sources, 'problems' => $problems];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>> one card for each person of the shot no keyframe before it already holds: the approved image of its cell, or why the shot waits; a person whose state the data does not settle stays a problem, never another cell
     */
    private function characterCards(array $context, array $shot, bool $keyframe = true): array
    {
        $shotId = (string) $shot['id'];
        $cards = [];

        foreach ((array) ($context['people']['bindings'][$shotId] ?? []) as $binding) {
            if ($binding['type'] === 'identity_master') {
                $cards[] = $this->personIdentityCard($context, $shot, $binding);

                continue;
            }

            if ($binding['type'] === 'continuity') {
                continue;
            }

            if (! $keyframe && ($context['identity_masters'] ?? false) && ($binding['type'] === 'unresolved' || ! isset($context['people_images'][$binding['cell']]))) {
                $cards[] = $this->personIdentityCard($context, $shot, $binding);

                continue;
            }

            if ($binding['type'] === 'unresolved') {
                $cards[] = $this->card('character', (string) $binding['character'], [], [], null, (string) $binding['problem'], []);

                continue;
            }

            $cell = $context['people_cells'][$binding['cell']];
            $image = $context['people_images'][$binding['cell']] ?? null;
            $worn = isset($cell['outfit']) ? 'nguồn chưa nêu bảo hộ bổ sung — dùng trang phục kịch bản làm ảnh nhận diện' : ($cell['items'] === [] ? 'không' : implode(', ', $cell['items']));
            $source = $image === null ? null : [
                'image_id' => $image['image_id'],
                'candidate_id' => $image['image_id'],
                'artifact_id' => $image['master_artifact_id'],
                'sha256' => $image['master_sha256'],
                'code' => $image['master_code'].' · '.$cell['code'],
                'cell_id' => $cell['id'],
                'cell_code' => $cell['code'],
                'cell_row' => $image['cell_row'],
                'cell_column' => $image['cell_column'],
                'character' => $cell['character'],
                'view' => $cell['view'],
                'items' => $cell['items'],
                ...(isset($cell['outfit']) ? ['protection_source' => 'not_stated'] : []),
                'fingerprint' => $cell['fingerprint'],
                'master_artifact_id' => $image['master_artifact_id'],
                'master_sha256' => $image['master_sha256'],
                'decision_id' => $image['decision_id'],
            ];
            $where = $image === null ? '' : ' · master nguyên tấm, ô '.$cell['code'].' (hàng '.$image['cell_row'].', cột '.$image['cell_column'].')';
            $cards[] = ['detail' => $cell['character'].' · '.$cell['view'].' · bảo hộ: '.$worn.$where] + $this->card('character', (string) $cell['code'], [], [], $source, $image === null ? 'Chưa có ảnh nhân vật đã duyệt cho '.$cell['code'] : null, []);
        }

        return $cards;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $shot  a stored shot
     * @param  array<string, mixed>  $binding  the binding of a person of the shot that has no approved cell of its own look
     * @return array<string, mixed> the card of a person in a clip made from reference images: the approved master that gives who the person is, sent whole, with the cells it holds; what the person wears in the shot is what the source states, kept as it is, null when nothing says. No approved look cell of the shot is needed, and what is missing about the clothes is never shown as a missing image
     */
    private function personIdentityCard(array $context, array $shot, array $binding): array
    {
        $character = (string) $binding['character'];
        $person = collect((array) ($shot['people'] ?? []))->firstWhere('character', $character) ?? [];
        $face = ($person['face_visibility'] ?? null) === 'visible' || ($person['view'] ?? null) === 'face_visible';
        $found = $this->identities[$character.'|'.(int) $face] ??= $this->characters->identityMaster((string) $context['project_id'], $character, $context['people_descriptions'][$character] ?? null, (array) $context['people_settings'], $face);

        if ($found['source'] === null) {
            return $this->card('character', $character, [], [], null, (string) $found['problem'], []);
        }

        $items = MotoCharacterPlanner::statedItems($shot, $character, (array) $context['people_shots']);
        $master = $found['source'];
        $source = [
            'image_id' => $master['image_id'],
            'candidate_id' => $master['image_id'],
            'artifact_id' => $master['master_artifact_id'],
            'sha256' => $master['master_sha256'],
            'code' => $master['master_code'],
            'character' => $character,
            'view' => (string) $binding['view'],
            'reference_mode' => 'identity_master',
            'items' => $items,
            'protection_source' => $items === null ? 'not_stated' : 'stated',
            'master_cells' => $master['master_cells'],
            'fingerprint' => $master['identity_fingerprint'],
            'master_artifact_id' => $master['master_artifact_id'],
            'master_sha256' => $master['master_sha256'],
            'decision_id' => $master['decision_id'],
        ];
        $worn = match (true) {
            $items === null => 'nguồn chưa nêu bảo hộ — trang phục lấy theo nội dung shot',
            $items === [] => 'nguồn ghi không có',
            default => 'theo nguồn: '.implode(', ', $items),
        };

        return ['detail' => $character.' · '.$binding['view'].' · master nhận diện nguyên tấm · bảo hộ: '.$worn] + $this->card('character', $character, [], [], $source, null, []);
    }

    /**
     * @param  list<string>  $parts
     * @param  list<array<string, mixed>>  $needs
     * @param  ?array<string, mixed>  $source
     * @param  list<array{artifact_id: string, code: string}>  $options
     * @return array<string, mixed>
     */
    private function card(string $kind, ?string $target, array $parts, array $needs, ?array $source, ?string $problem, array $options): array
    {
        return [
            'empty' => false,
            'kind' => $kind,
            'name' => self::KINDS[$kind][0].($target === null ? '' : ' '.$target),
            'status' => self::KINDS[$kind][1],
            'role' => self::ROLES[$kind][2],
            'chosen' => 'plan',
            'reset' => null,
            'target' => $target,
            'parts' => $parts,
            'purposes' => array_values(array_map(static fn (array $need): string => (string) $need['purpose'], $needs)),
            'source' => $source,
            'problem' => $problem,
            'options' => $options,
        ];
    }

    /** @return array{source: ?array{image_id: string, artifact_id: string, sha256: string, code: string}, problem: ?string} the master of the model sheet approved for the current design */
    private function sheet(string $projectId): array
    {
        try {
            $sheet = $this->sheets->approvedSheet($projectId, false);
        } catch (RuntimeException $e) {
            return ['source' => null, 'problem' => $e->getMessage()];
        }

        return ['source' => [
            'image_id' => (string) $sheet['master_image_id'],
            'artifact_id' => (string) $sheet['master_artifact_id'],
            'sha256' => (string) $sheet['master_artifact_sha256'],
            'code' => (string) $this->images->findImageCode($sheet['master_image_id']),
        ], 'problem' => null];
    }

    /** @return array{masters: array<string, array{image_id: string, artifact_id: string, sha256: string, code: string, parts: list<string>}>, part_masters: array<string, string>, problem: ?string} every approved Reference master with the parts it still answers, and the master whose approved crop answers each part now */
    private function masters(string $projectId): array
    {
        try {
            $preview = $this->references->preview($projectId);
            $state = $this->references->state($projectId, $preview);
        } catch (RuntimeException $e) {
            return ['masters' => [], 'part_masters' => [], 'problem' => $e->getMessage()];
        }

        $references = array_column($preview['plan']['references'], null, 'id');
        $images = $this->images->findApprovedWithSelectedArtifact($projectId, PartsDetailService::MASTER);
        $masters = [];
        $byImage = [];

        foreach ($images as $image) {
            $artifact = $image->artifact;

            if ($artifact === null) {
                continue;
            }

            $parts = [];

            foreach ((array) ($image->prompt_spec_json['cells'] ?? []) as $cell) {
                if (($references[$cell['id'] ?? '']['fingerprint'] ?? null) === ($cell['fingerprint'] ?? false)) {
                    $parts[] = (string) $references[$cell['id']]['part'];
                }
            }

            $masters[(string) $artifact->id] = ['image_id' => (string) $image->id, 'artifact_id' => (string) $artifact->id, 'sha256' => (string) $artifact->sha256, 'code' => (string) $image->image_code, 'parts' => $parts];
            $byImage[(string) $image->id] = (string) $artifact->id;
        }

        $partMasters = [];

        foreach ($references as $id => $reference) {
            $master = $byImage[$state[$id]['crop']['master_image_id'] ?? ''] ?? null;

            if (($state[$id]['status'] ?? null) === 'approved' && $master !== null) {
                $partMasters[(string) $reference['part']] = $master;
            }
        }

        return ['masters' => $masters, 'part_masters' => $partMasters, 'problem' => null];
    }

    /** @return array<string, array{image_id: string, artifact_id: string, sha256: string, code: string, name: string, location: string, light: string}> the background images chosen at Phase 5 that the location step hands on (LocationSourceService::handedImages), by background, with the name, place and light of the set in use; a choice needs no approved status on its image. A set whose plates render on their own hands every choice whose image is still the one that was chosen; in a set rendered under the shared reference an image that no longer belongs to the image plan — a variant whose standard image changed or cannot be used — is left out */
    private function plates(string $projectId): array
    {
        $selection = $this->locations->selection($projectId);
        $chosen = $this->locations->handedImages($projectId, $selection);
        $set = is_string($selection['text']['stage_id'] ?? null) ? $this->stages->findStageForProject($projectId, $selection['text']['stage_id']) : null;
        $records = array_column((array) ($set?->output_json['derived']['images'] ?? []), null, 'id');
        $codes = $this->images->findImageCodesByIds($projectId, array_filter(array_column($chosen, 'image_id')));
        $artifacts = $this->artifacts->findOwnedArtifactsByIds($projectId, array_filter(array_column($chosen, 'artifact_id')))->keyBy('id');
        $plates = [];

        foreach ($chosen as $background => $image) {
            $artifact = $artifacts->get($image['artifact_id'] ?? null);

            if ($artifact !== null && (string) $artifact->design_image_id === (string) ($image['image_id'] ?? '') && (string) $artifact->sha256 === (string) ($image['sha256'] ?? '')) {
                $record = (array) ($records[$background] ?? []);
                $plates[(string) $background] = ['image_id' => (string) $image['image_id'], 'artifact_id' => (string) $artifact->id, 'sha256' => (string) $artifact->sha256, 'code' => (string) ($codes[$image['image_id']] ?? ''),
                    'name' => (string) ($record['name'] ?? ''), 'location' => (string) ($record['location']['id'] ?? ''), 'light' => (string) ($record['light']['description'] ?? '')];
            }
        }

        ksort($plates);

        return $plates;
    }
}
