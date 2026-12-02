<?php

declare(strict_types=1);

namespace App\Services\Video\Script;

use App\Enums\PlanningStageName;
use App\Models\VideoPlanningStage;
use App\Repositories\Interfaces\VideoPlanningStageRepositoryInterface;
use App\Repositories\Interfaces\VideoProjectRepositoryInterface;
use App\Services\Video\PlanningStageStore;
use App\Video\Moto\MotoCheckRules;
use App\Video\Moto\MotoContract;
use App\Video\Script\ProjectsScriptDocument;
use App\Video\Script\ScriptEvaluation;
use App\Video\Superyacht\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;

/**
 * A hand revision of a moto script: the beat fields a person may replace, the revised script checked against the
 * current contract like a run of the model, previewed and — with the approved patch hash — stored as a new run that
 * names the run it revises. The run it revises stays as it was; nothing is approved here.
 */
final class ScriptRevision
{
    /** @var list<string> the beat fields a hand revision may replace */
    private const REVISABLE = ['purpose', 'visual', 'location', 'on_screen', 'design_refs', 'in_use', 'configurations', 'situation', 'link', 'sfx'];

    public function __construct(
        private readonly PlanningStageStore $stageStore,
        private readonly ScriptSourceService $sources,
        private readonly ScriptInputBuilder $inputs,
        private readonly ScriptAnswer $answers,
        private readonly ScriptEvaluation $evaluation,
        private readonly VideoPlanningStageRepositoryInterface $stages,
        private readonly VideoProjectRepositoryInterface $projects,
    ) {}

    /**
     * @param  array{reason?: mixed, beats?: mixed}  $patch  why the script is revised and, per beat id, the fields of REVISABLE that replace its own; the act, state, time jump and duration of a beat stay as written
     * @param  ?string  $expected  the patch hash of the preview the reviewer approved; required to write
     * @return array{passed: bool, reason: string, source: ?array<string, mixed>, prompt: ?string, changes: list<array{path: string, purpose: string, visual: string, before: string, after: string}>, check: ?array<string, mixed>, content_hash: ?string, patch_hash: ?string, revision_stage_id: ?string, revision: ?int} the revised moto script checked against the current contract like a run of the model, only for a run written from the sources the project uses now; previewed or, with $write and the approved patch hash, stored as a new run that names the run it revises; the revised run is not approved and the run it revises stays as it was
     */
    public function revise(string $projectId, string $stageId, array $patch, bool $write, ?string $expected, ?string $actor): array
    {
        $report = ['passed' => false, 'reason' => '', 'source' => null, 'prompt' => null, 'validation' => null, 'changes' => [], 'check' => null, 'content_hash' => null, 'patch_hash' => null, 'revision_stage_id' => null, 'revision' => null];
        $stage = $this->sources->scriptStage($projectId, $stageId);

        if ($stage === null) {
            return ['reason' => 'Bản kịch bản này không thuộc dự án hoặc chưa chạy thành công.'] + $report;
        }

        [$evaluation, $problem] = $this->sources->inspect($projectId, $stage);

        if ($problem !== null) {
            return ['reason' => $problem] + $report;
        }

        $document = (array) $evaluation['document'];

        if (! in_array($document['format'] ?? null, [MotoContract::SCRIPT_FORMAT, MotoContract::SCRIPT_FORMAT_V2], true)) {
            return ['reason' => 'Sửa tay chỉ áp dụng cho kịch bản '.MotoContract::SCRIPT_FORMAT.' hoặc '.MotoContract::SCRIPT_FORMAT_V2.'.'] + $report;
        }

        $beats = $patch['beats'] ?? null;
        $ids = array_column((array) $document['data']['beats'], 'id');

        if (! is_string($patch['reason'] ?? null) || trim($patch['reason']) === '' || ! is_array($beats) || $beats === [] || array_is_list($beats)) {
            return ['reason' => 'Bản sửa cần reason và beats theo mã beat.'] + $report;
        }

        foreach ($beats as $id => $fields) {
            if (! in_array($id, $ids, true) || ! is_array($fields) || $fields === [] || array_is_list($fields) || array_diff(array_keys($fields), self::REVISABLE) !== []) {
                return ['reason' => "Bản sửa {$id}: chỉ sửa ".implode(', ', self::REVISABLE).' của một beat có trong kịch bản.'] + $report;
            }
        }

        $selection = $this->sources->selection($projectId);
        $report['source'] = [
            'stage_id' => (string) $stage->id,
            'revision' => (int) $stage->planning_revision,
            'content_hash' => (string) $evaluation['content_hash'],
            'approved' => $selection !== null && $selection['stage_id'] === (string) $stage->id,
        ];

        try {
            $run = $this->inputs->build($projectId);
        } catch (\Throwable $e) {
            return ['reason' => 'Chưa dựng được hợp đồng và nguồn hiện hành: '.$e->getMessage()] + $report;
        }

        $pinned = (array) (PlanningStageStore::metadataOf(is_array($stage->input_json) ? $stage->input_json : null)['source'] ?? []);
        $current = $run['metadata']['source'];

        if (CanonicalJson::hash($pinned) !== CanonicalJson::hash($current)) {
            return ['reason' => "Bản rev {$stage->planning_revision} viết từ thiết kế ".($pinned['design_stage_id'] ?? '—').' và model sheet '.($pinned['model_sheet']['review_stage_id'] ?? '—')
                .'; dự án đang dùng thiết kế '.$current['design_stage_id'].' và model sheet '.($current['model_sheet']['review_stage_id'] ?? '—')
                .' — không chuyển kịch bản sang nguồn khác bằng bản sửa tay; viết lại để có bản mới.'] + $report;
        }

        $report['prompt'] = 'Prompt '.$run['phase']->phase_code.' revision '.$run['phase']->revision;
        $report['sources'] = $current;
        $revised = $document;
        $revised['prompt_version'] = $run['prompt_version'];

        foreach ($revised['data']['beats'] as &$beat) {
            $original = $beat;

            foreach ((array) ($beats[$beat['id']] ?? []) as $key => $value) {
                if ($beat[$key] !== $value) {
                    $report['changes'][] = [
                        'path' => "{$beat['id']}.{$key}",
                        'purpose' => (string) $original['purpose'],
                        'visual' => (string) $original['visual'],
                        'before' => (string) json_encode($beat[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'after' => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ];
                    $beat[$key] = $value;
                }
            }
        }

        unset($beat);

        if ($report['changes'] === []) {
            return ['reason' => 'Bản sửa không đổi trường nào của kịch bản.'] + $report;
        }

        $raw = (string) json_encode($revised, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $result = $this->evaluation->of($raw, $run['metadata']['manifest'], $run['metadata']['context'], $current, $run['adapter']);
        // The policy the revision is checked by: the one a run made now pins, never one sent with the request.
        $report['validation'] = $run['adapter'] instanceof ProjectsScriptDocument ? $run['adapter']->validation((array) $run['metadata']['context']) : null;
        $report['check'] = $result['check'];
        $report['content_hash'] = $result['content_hash'];
        // The hash binds what the reviewer saw: the run input it was checked with (brief, settings, sources) and its validation policy, so an apply under anything else is refused.
        $report['patch_hash'] = CanonicalJson::hash(['of' => $report['source'], 'patch' => $patch, 'contract' => $result['contract'], 'source' => $current, 'content_hash' => $result['content_hash'], 'input' => $this->stageStore->inputHash($run['input']), 'validation' => $report['validation']]);
        $report['passed'] = $result['content_hash'] !== null && MotoCheckRules::usable((array) $result['check']) && ($result['check']['status'] ?? null) === 'ok';

        if (! $report['passed']) {
            return ['reason' => 'Bản sửa chưa qua kiểm của hợp đồng hiện hành.'] + $report;
        }

        if (! $write) {
            return ['reason' => 'preview'] + $report;
        }

        if ($expected === null || ! hash_equals($report['patch_hash'], $expected)) {
            return ['reason' => 'Mã xem trước không khớp bản sửa này — xem trước lại rồi duyệt đúng mã.'] + $report;
        }

        $metadata = $run['metadata'] + ['revision' => [
            'of' => $report['source'],
            'reason' => trim($patch['reason']),
            'patch' => $patch,
            'patch_hash' => $report['patch_hash'],
            'changes' => $report['changes'],
            'actor' => $actor,
            'revised_at' => now()->toIso8601String(),
        ]];
        $sourceRaw = hash('sha256', (string) $stage->raw_response);
        $previewInput = $this->stageStore->inputHash($run['input']);
        $input = $run['input'] + ['revision_of' => (string) $stage->id, 'patch_hash' => $report['patch_hash']];
        // The same approved patch sent again names the revision it stored, before the newer-run rule would refuse it as newer than its source.
        $existing = $this->storedRevision($projectId, $input);

        if ($existing !== null) {
            return ['reason' => 'already_applied', 'revision_stage_id' => (string) $existing->id, 'revision' => (int) $existing->planning_revision] + $report;
        }

        $refusal = null;
        // A new row every time (a script run whose lease ran out keeps its own answer and cost); the source is read again under the project lock.
        [$claimed, $token, $claimReason] = $this->stageStore->claimProjectStage($projectId, PlanningStageName::SCRIPT, $input, false, $metadata, function () use ($projectId, $stage, $sourceRaw, &$refusal): bool {
            $refusal = $this->sourceChanged($projectId, (string) $stage->id, $sourceRaw) ?? $this->newerProblem($projectId, $stage, null);

            return $refusal !== null;
        }, reuseExpired: false);

        if ($token === null) {
            $existing = $this->storedRevision($projectId, $input);

            return match (true) {
                $existing !== null => ['reason' => 'already_applied', 'revision_stage_id' => (string) $existing->id, 'revision' => (int) $existing->planning_revision] + $report,
                $claimReason === 'refused' => ['reason' => (string) $refusal] + $report,
                $claimReason === 'claimed_by_other' => ['reason' => 'Đang có một lượt viết kịch bản chạy cho dự án này — đợi xong rồi thử lại.'] + $report,
                default => ['reason' => $claimReason] + $report,
            };
        }

        try {
            $output = $this->answers->output($run, $result);
            // The claim only reserved the row: the revision is published here, under the project lock, from the sources as they are now.
            $previewValidation = $report['validation'];
            $problem = DB::transaction(function () use ($projectId, $stage, $sourceRaw, $previewInput, $previewValidation, $claimed, $token, $raw, $output, $run): ?string {
                $this->projects->lockProject($projectId);
                $problem = $this->publishProblem($projectId, $stage, (string) $claimed->id, $sourceRaw, $previewInput, $previewValidation);

                if ($problem !== null) {
                    return $problem;
                }

                return $this->stageStore->finishSucceeded((string) $claimed->id, (string) $token, $raw, $output, ['instruction_version' => $run['prompt_version'], 'tokens_in' => 0, 'tokens_out' => 0, 'cost_usd' => 0])
                    ? null
                    : 'Lượt lưu bị giành mất — tải lại rồi thử lại.';
            });
        } catch (\Throwable $e) {
            $this->stageStore->releaseClaim((string) $claimed->id, 'Bản sửa kịch bản không lưu được: '.$e->getMessage(), (string) $token);

            throw $e;
        }

        if ($problem !== null) {
            $this->stageStore->releaseClaim((string) $claimed->id, 'Bản sửa kịch bản không được công bố: '.$problem, (string) $token);

            return ['reason' => $problem] + $report;
        }

        return ['reason' => 'applied', 'revision_stage_id' => (string) $claimed->id, 'revision' => (int) $claimed->planning_revision] + $report;
    }

    /**
     * Read under the project lock, just before a revision is published.
     *
     * @param  string  $claimedId  the row the revision is published in, never counted as a newer script
     * @param  string  $previewInput  the input hash of the run the approved preview was checked with
     * @param  ?array<string, mixed>  $previewValidation  the validation policy that preview was checked by
     * @return ?string why the revision may no longer be published: its source changed, a newer script was stored since, or the run the project would make now — sources, contract, brief, settings, validation policy — is not the one the preview was checked with
     */
    private function publishProblem(string $projectId, VideoPlanningStage $source, string $claimedId, string $sourceRaw, string $previewInput, ?array $previewValidation): ?string
    {
        $problem = $this->sourceChanged($projectId, (string) $source->id, $sourceRaw) ?? $this->newerProblem($projectId, $source, $claimedId);

        if ($problem !== null) {
            return $problem;
        }

        try {
            $fresh = $this->inputs->build($projectId);
        } catch (\Throwable $e) {
            return 'Không dựng lại được nguồn hiện hành của dự án ('.$e->getMessage().') — không lưu bản sửa.';
        }

        $validation = $fresh['adapter'] instanceof ProjectsScriptDocument ? $fresh['adapter']->validation((array) $fresh['metadata']['context']) : null;

        return hash_equals($previewInput, $this->stageStore->inputHash($fresh['input'])) && $validation == $previewValidation
            ? null
            : 'Nguồn, hợp đồng hoặc chính sách của dự án đã đổi sau bản xem trước — không lưu bản sửa; xem trước lại.';
    }

    /** @return ?string why the run a revision is written from can no longer be its source: it is gone, no longer succeeded or its answer changed */
    private function sourceChanged(string $projectId, string $stageId, string $rawSha256): ?string
    {
        $now = $this->sources->scriptStage($projectId, $stageId);

        return $now === null || ! hash_equals($rawSha256, hash('sha256', (string) $now->raw_response))
            ? 'Bản kịch bản nguồn đã đổi hoặc không còn sau bản xem trước — không lưu bản sửa; xem trước lại.'
            : null;
    }

    /**
     * @param  ?string  $claimedId  the row a revision is being published in, left out of the count
     * @return ?string why a revision of this script would no longer be written from the newest one: a newer script — a run of the model or another revision — was stored since
     */
    private function newerProblem(string $projectId, VideoPlanningStage $source, ?string $claimedId): ?string
    {
        $newer = $this->stages->findNewerSucceededStage($projectId, PlanningStageName::SCRIPT, (int) $source->planning_revision, $claimedId);

        return $newer === null
            ? null
            : "Dự án đã có bản kịch bản mới hơn (rev {$newer->planning_revision}) — chỉ sửa tay bản mới nhất.";
    }

    /** @param  array<string, mixed>  $input  the input of a revision run */
    private function storedRevision(string $projectId, array $input): ?VideoPlanningStage
    {
        return $this->stages->findSucceededStageByInputHash($projectId, PlanningStageName::SCRIPT, $this->stageStore->inputHash($input));
    }
}
