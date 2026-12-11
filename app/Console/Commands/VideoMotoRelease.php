<?php

namespace App\Console\Commands;

use App\Enums\PlanningStageName;
use App\Enums\VideoPlanningStageStatus;
use App\Models\VideoPlanningStage;
use App\Models\VideoProject;
use App\Services\Video\DesignApprovalLock;
use App\Services\Video\DesignDna\DesignDnaService;
use App\Services\Video\MotoReleaseTransitionService;
use App\Services\Video\MotoStoryRestartService;
use App\Video\Moto\MotoContract;
use App\Video\Moto\MotoPipelineRelease;
use App\Video\Superyacht\Spec\PhaseResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VideoMotoRelease extends Command
{
    protected $signature = 'video:moto-release
        {project? : Video project id; without it the command lists the moto projects that pinned no release}
        {--to= : With a project: the release it moves to, the direct successor of the one it pinned}
        {--reason= : Why the project moves}
        {--dna-contracts : Without a project: list the moto projects whose design stands on a DNA and that pinned no Phase 2 contract yet, to pin the contract of that DNA}
        {--restart-dna : With a project and --to: the controlled DNA restart MotoPipelineRelease::RESTART_DNA allows — the old Phase 2 contract is kept in the history of releases and unpinned, so the next DNA run uses the target release}
        {--restart-story : With a project and --to: the controlled story restart MotoPipelineRelease::RESTART_STORY allows — the ideas step, Phase 4 and Phase 5 move to the target release; the release left and the script and background selections are kept in the history of releases, then both selections are unset}
        {--undo : With --restart-dna or --restart-story and a project: undo the restart it is still under — back to the release it moved from, with what the restart kept in the history set again; refused once a new source exists}
        {--expected-plan= : With --restart-dna or --restart-story and --apply: the plan hash the preview gave; the move is refused when the plan changed since}
        {--apply : Store the change with the project and keep it in the history of its releases}';

    protected $description = 'Preview (or with --apply store) the release of moto projects. Without a project: every moto project that pinned no release is pinned to what it ran under before the current default — the legacy release when it already ran Phase 2, otherwise the release new projects took before. With a project and --to: the project moves to the next release when no step that release replaces has a selection or a run in progress; with --restart-dna, the one restart of Phase 2 and 3 the release policy allows; with --restart-story, the one restart of the ideas step, Phase 4 and Phase 5. No model is called, no run is deleted.';

    public function handle(PhaseResolver $resolver): int
    {
        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'Mode: APPLY' : 'Mode: PREVIEW (read-only, nothing written)');

        if ($this->option('dna-contracts')) {
            return $this->pinDnaContracts($apply);
        }

        if ($this->option('restart-dna') && $this->option('restart-story')) {
            return $this->failWith('Chỉ dùng một trong --restart-dna và --restart-story.');
        }

        if ($this->option('restart-story')) {
            return match (true) {
                $this->argument('project') === null => $this->failWith('--restart-story cần một dự án và --to.'),
                (bool) $this->option('undo') => $this->undoStoryRestart((string) $this->argument('project'), $apply, app(MotoStoryRestartService::class)),
                default => $this->restartStory((string) $this->argument('project'), $apply, app(MotoStoryRestartService::class)),
            };
        }

        if ($this->option('restart-dna')) {
            return match (true) {
                $this->argument('project') === null => $this->failWith('--restart-dna cần một dự án và --to.'),
                (bool) $this->option('undo') => $this->undoRestart((string) $this->argument('project'), $apply, app(MotoReleaseTransitionService::class)),
                default => $this->restartDna((string) $this->argument('project'), $apply, app(MotoReleaseTransitionService::class)),
            };
        }

        if ($this->option('undo')) {
            return $this->failWith('--undo chỉ dùng cùng --restart-dna hoặc --restart-story.');
        }

        return $this->argument('project') === null ? $this->pinInherited($apply) : $this->move((string) $this->argument('project'), $apply, $resolver);
    }

    /**
     * Shows the plan of the controlled story restart, or applies it against the previewed plan hash; the service checks and writes.
     */
    private function restartStory(string $projectId, bool $apply, MotoStoryRestartService $restarts): int
    {
        $to = trim((string) $this->option('to'));
        $reason = trim((string) $this->option('reason'));
        $expected = trim((string) $this->option('expected-plan'));

        if ($to === '' || $reason === '') {
            return $this->failWith('Cần --to và --reason.');
        }

        if ($apply && $expected === '') {
            return $this->failWith('--apply cần --expected-plan=<hash> lấy từ bản xem trước.');
        }

        $result = $apply ? $restarts->apply($projectId, $to, $reason, $expected) : $restarts->preview($projectId, $to);

        $this->line("Dự án {$projectId}");
        $this->line('Release hiện tại: '.($result['from'] ?? 'chưa ghim').' → đích: '.$result['to']);
        $this->line('Lý do: '.$reason);
        $this->line('Phase đổi pin: '.(implode(', ', $result['changed_phases']) ?: 'không phase nào').'.');
        $this->line('Action đổi: '.(implode(', ', $result['changed_actions']) ?: 'không action nào').'.');
        $this->line('Policy đổi: '.(implode(', ', $result['changed_policy']) ?: 'không bước nào').'.');

        foreach ($result['next'] as $code => $next) {
            $this->line("Lượt mới {$code} ({$next['action']}): revision {$next['revision']} · {$next['phase_id']} · sha256 {$next['sha256']} · bundle {$next['bundle_hash']}");
        }

        foreach ($result['selections'] as $key => $selection) {
            $this->line("Lựa chọn {$key} hiện tại: ".($selection === null ? 'không có' : "lượt {$selection['stage_id']} · phê duyệt {$selection['approval_id']} · content {$selection['content_hash']} · sha256 {$selection['sha256']}"));
        }

        $this->line('Lưu vào lịch sử rồi bỏ: '.(implode(', ', $result['saved_selections']) ?: 'không lựa chọn nào').'.');

        foreach ($result['sources'] as $source => $id) {
            $this->line("Nguồn {$source}: ".($id ?? 'không có'));
        }

        foreach ($result['kept'] as $kept) {
            $this->line('Giữ: '.$kept);
        }

        foreach ($result['rerun'] as $rerun) {
            $this->line('Người dùng chạy lại: '.$rerun);
        }

        $this->line('Hash kế hoạch: '.$result['plan_hash']);

        foreach ($result['problems'] as $problem) {
            $this->error('Dừng: '.$problem);
        }

        if ($result['state'] === MotoStoryRestartService::ALREADY) {
            $this->info((string) $result['message']);

            return self::SUCCESS;
        }

        if ($result['state'] !== MotoStoryRestartService::READY) {
            return self::FAILURE;
        }

        if (! $apply) {
            $this->info("Chuyển được. Chạy lại với --apply --expected-plan={$result['plan_hash']} để ghi; không gọi model.");

            return self::SUCCESS;
        }

        if (! ($result['applied'] ?? false)) {
            return self::FAILURE;
        }

        $this->info("Đã chuyển lúc {$result['change']['at']}: release {$result['to']}; release cũ và lựa chọn kịch bản, bối cảnh lưu trong lịch sử rồi được bỏ. Không gọi model; tạo lại ý tưởng, kịch bản rồi bối cảnh trên màn hình hiện có.");

        return self::SUCCESS;
    }

    /**
     * Shows the plan of undoing the story restart the project is still under, or applies it against the previewed plan hash.
     * --to is optional: given, it must be the release the undo goes back to.
     */
    private function undoStoryRestart(string $projectId, bool $apply, MotoStoryRestartService $restarts): int
    {
        $to = trim((string) $this->option('to'));
        $reason = trim((string) $this->option('reason'));
        $expected = trim((string) $this->option('expected-plan'));

        if ($reason === '') {
            return $this->failWith('Cần --reason.');
        }

        if ($apply && $expected === '') {
            return $this->failWith('--apply cần --expected-plan=<hash> lấy từ bản xem trước.');
        }

        $preview = $restarts->previewUndo($projectId);

        if ($to !== '' && $preview['to'] !== null && $to !== $preview['to']) {
            return $this->failWith("--undo quay về {$preview['to']}, không phải {$to}.");
        }

        $result = $apply ? $restarts->applyUndo($projectId, $reason, $expected) : $preview;

        $this->line("Dự án {$projectId}");
        $this->line('Quay về: '.($result['from'] ?? 'chưa ghim').' → '.($result['to'] ?? 'không xác định'));
        $this->line('Lý do: '.$reason);

        foreach ($result['restored'] as $key => $restored) {
            $this->line("Đặt lại {$key}: lượt ".($restored['stage_id'] ?? 'không xác định'));
        }

        foreach ($result['kept'] as $kept) {
            $this->line('Giữ: '.$kept);
        }

        $this->line('Hash kế hoạch: '.$result['plan_hash']);

        foreach ($result['problems'] as $problem) {
            $this->error('Dừng: '.$problem);
        }

        if ($result['state'] === MotoStoryRestartService::ALREADY) {
            $this->info((string) $result['message']);

            return self::SUCCESS;
        }

        if ($result['state'] !== MotoStoryRestartService::READY) {
            return self::FAILURE;
        }

        if (! $apply) {
            $this->info("Quay về được. Chạy lại với --apply --expected-plan={$result['plan_hash']} để ghi; không gọi model.");

            return self::SUCCESS;
        }

        if (! ($result['applied'] ?? false)) {
            return self::FAILURE;
        }

        $this->info("Đã quay về lúc {$result['change']['at']}: release {$result['to']}, lựa chọn kịch bản và bối cảnh đã lưu được đặt lại, lần restart và lần quay về ở lại trong lịch sử. Không gọi model.");

        return self::SUCCESS;
    }

    /**
     * Shows the plan of the controlled DNA restart, or applies it against the previewed plan hash; the service checks and writes.
     */
    private function restartDna(string $projectId, bool $apply, MotoReleaseTransitionService $transitions): int
    {
        $to = trim((string) $this->option('to'));
        $reason = trim((string) $this->option('reason'));
        $expected = trim((string) $this->option('expected-plan'));

        if ($to === '' || $reason === '') {
            return $this->failWith('Cần --to và --reason.');
        }

        if ($apply && $expected === '') {
            return $this->failWith('--apply cần --expected-plan=<hash> lấy từ bản xem trước.');
        }

        $result = $apply ? $transitions->apply($projectId, $to, $reason, $expected) : $transitions->preview($projectId, $to);
        $contract = $result['dna_contract'];

        $this->line("Dự án {$projectId}");
        $this->line('Release hiện tại: '.($result['from'] ?? 'chưa ghim').' → đích: '.$result['to']);
        $this->line('Lý do: '.$reason);
        $this->line('Hợp đồng Phase 2 đang ghim: '.($contract === null ? 'không có' : "phase {$contract['phase_id']} rev {$contract['revision']}, bundle {$contract['bundle_hash']}, DNA {$contract['dna_stage_id']}"));
        $this->line('Phase đổi pin: '.(implode(', ', $result['changed_phases']) ?: 'không phase nào').'.');

        foreach ($result['next'] as $code => $next) {
            $this->line("Lượt mới {$code} ({$next['action']}): revision {$next['revision']} · {$next['phase_id']} · sha256 {$next['sha256']} · bundle {$next['bundle_hash']}");
        }

        foreach ($result['sources'] as $source => $id) {
            $this->line("Nguồn {$source}: ".($id ?? 'không có'));
        }

        foreach ($result['kept'] as $kept) {
            $this->line('Giữ: '.$kept);
        }

        foreach ($result['rerun'] as $rerun) {
            $this->line('Người dùng chạy lại: '.$rerun);
        }

        $this->line('Hash kế hoạch: '.$result['plan_hash']);

        foreach ($result['problems'] as $problem) {
            $this->error('Dừng: '.$problem);
        }

        if ($result['state'] === MotoReleaseTransitionService::ALREADY) {
            $this->info((string) $result['message']);

            return self::SUCCESS;
        }

        if ($result['state'] !== MotoReleaseTransitionService::READY) {
            return self::FAILURE;
        }

        if (! $apply) {
            $this->info("Chuyển được. Chạy lại với --apply --expected-plan={$result['plan_hash']} để ghi; không gọi model.");

            return self::SUCCESS;
        }

        if (! ($result['applied'] ?? false)) {
            return self::FAILURE;
        }

        $this->info("Đã chuyển lúc {$result['change']['at']}: release {$result['to']}, hợp đồng Phase 2 cũ lưu trong lịch sử và bỏ ghim. Không gọi model; chạy lại Phase 2 rồi Phase 3 trên màn hình hiện có.");

        return self::SUCCESS;
    }

    /**
     * Shows the plan of undoing the restart the project is still under, or applies it against the previewed plan hash; the
     * service checks, verifies the kept contract and writes. --to is optional: given, it must be the release the undo goes back to.
     */
    private function undoRestart(string $projectId, bool $apply, MotoReleaseTransitionService $transitions): int
    {
        $to = trim((string) $this->option('to'));
        $reason = trim((string) $this->option('reason'));
        $expected = trim((string) $this->option('expected-plan'));

        if ($reason === '') {
            return $this->failWith('Cần --reason.');
        }

        if ($apply && $expected === '') {
            return $this->failWith('--apply cần --expected-plan=<hash> lấy từ bản xem trước.');
        }

        $preview = $transitions->previewUndo($projectId);

        if ($to !== '' && $preview['to'] !== null && $to !== $preview['to']) {
            return $this->failWith("--undo quay về {$preview['to']}, không phải {$to}.");
        }

        $result = $apply ? $transitions->applyUndo($projectId, $reason, $expected) : $preview;
        $contract = $result['dna_contract'];

        $this->line("Dự án {$projectId}");
        $this->line('Quay về: '.($result['from'] ?? 'chưa ghim').' → '.($result['to'] ?? 'không xác định'));
        $this->line('Lý do: '.$reason);
        $this->line('Hợp đồng Phase 2 ghim lại: '.($contract === null ? 'không có' : "phase {$contract['phase_id']} rev {$contract['revision']}, bundle {$contract['bundle_hash']}, DNA {$contract['dna_stage_id']}"));

        foreach ($result['kept'] as $kept) {
            $this->line('Giữ: '.$kept);
        }

        $this->line('Hash kế hoạch: '.$result['plan_hash']);

        foreach ($result['problems'] as $problem) {
            $this->error('Dừng: '.$problem);
        }

        if ($result['state'] === MotoReleaseTransitionService::ALREADY) {
            $this->info((string) $result['message']);

            return self::SUCCESS;
        }

        if ($result['state'] !== MotoReleaseTransitionService::READY) {
            return self::FAILURE;
        }

        if (! $apply) {
            $this->info("Quay về được. Chạy lại với --apply --expected-plan={$result['plan_hash']} để ghi; không gọi model.");

            return self::SUCCESS;
        }

        if (! ($result['applied'] ?? false)) {
            return self::FAILURE;
        }

        $this->info("Đã quay về lúc {$result['change']['at']}: release {$result['to']}, hợp đồng Phase 2 đã xác minh được ghim lại, lần restart và lần quay về ở lại trong lịch sử. Không gọi model.");

        return self::SUCCESS;
    }

    /**
     * @return list<string> every phase code either release names, as PhaseResolver resolves them (extends included) — Phase 11 and 12 actions such as phase-11-edit and phase-12-review among them — never a fixed range; a release that does not resolve adds none
     */
    private static function phaseCodes(PhaseResolver $resolver, string $from, string $to): array
    {
        $codes = [];

        foreach ([$from, $to] as $release) {
            try {
                array_push($codes, ...array_keys($resolver->resolvedRelease(MotoContract::WORKFLOW, $release)['phases']));
            } catch (\RuntimeException) {
                continue;
            }
        }

        return array_values(array_unique($codes));
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    /**
     * @return int success when every moto project either keeps a Phase 2 contract, has no design to keep one for, or can pin the contract of the DNA its design stands on; failure when one cannot be determined. Running it again leaves a pinned contract as it is; no model is called and no run is changed
     */
    private function pinDnaContracts(bool $apply): int
    {
        $dna = app(DesignDnaService::class);
        $lock = app(DesignApprovalLock::class);
        $counts = ['pinned' => 0, 'to_pin' => 0, 'free' => 0, 'unknown' => 0];

        foreach (VideoProject::query()->with('article.category')->orderBy('created_at')->get() as $project) {
            if (! $this->moto($project)) {
                continue;
            }

            $label = "  {$project->id} · ".mb_substr((string) $project->title, 0, 40).' · '.MotoPipelineRelease::of($project).' · ';
            $kept = $project->metadata_json[DesignDnaService::CONTRACT_KEY] ?? null;

            if (is_array($kept['manifest'] ?? null)) {
                [$replayed, $broken] = $dna->replay($kept['manifest']);
                $broken ??= $replayed !== ($kept['bundle_hash'] ?? null) ? 'bundle hash của hợp đồng đã ghim không khớp manifest của nó' : null;

                if ($broken !== null) {
                    $counts['unknown']++;
                    $this->error($label.'hợp đồng ĐÃ GHIM không còn hợp lệ: '.$broken);

                    continue;
                }

                $counts['pinned']++;
                $this->line($label.'đã ghim Phase 2 revision '.($kept['phase_revision'] ?? '?'));

                continue;
            }

            $design = $lock->currentDesign((string) $project->id) ?? VideoPlanningStage::query()->withoutSnapshot()->where('project_id', $project->id)
                ->where('stage', PlanningStageName::YACHT_DESIGN->value)->whereNotNull('input_json->dna_stage_id')->whereNull('input_json->orphan_of_stage_id')->orderByDesc('planning_revision')->first();
            $source = $design?->input_json['dna_stage_id'] ?? null;

            if (! is_string($source) || $source === '') {
                $counts['free']++;
                $this->line($label.'chưa có thiết kế dựng trên DNA — không ghim, theo revision Phase 2 của bản phát hành');

                continue;
            }

            [$contract, $problem] = $dna->contractFrom((string) $project->id, $source);
            $problem ??= $apply ? $dna->pinContract((string) $project->id, $source) : null;

            if ($problem !== null) {
                $counts['unknown']++;
                $this->error($label.'KHÔNG xác định được hợp đồng: '.$problem);

                continue;
            }

            $counts['to_pin']++;
            $this->line($label.($apply ? 'ghim ' : 'sẽ ghim ')."Phase 2 revision {$contract['phase_revision']} (DNA ".substr($source, 0, 8).')');
        }

        $this->info("Đã ghim từ trước: {$counts['pinned']} · ".($apply ? 'vừa ghim' : 'sẽ ghim').": {$counts['to_pin']} · chưa có thiết kế: {$counts['free']} · không xác định được: {$counts['unknown']}.".($apply || $counts['to_pin'] === 0 ? '' : ' Chạy lại với --dna-contracts --apply để ghi.'));

        return $counts['unknown'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function pinInherited(bool $apply): int
    {
        $pinned = 0;

        foreach (VideoProject::query()->with('article.category')->orderBy('created_at')->get() as $project) {
            if (! $this->moto($project)) {
                continue;
            }

            $release = DB::transaction(function () use ($project, $apply): ?string {
                $locked = VideoProject::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
                $release = MotoPipelineRelease::inherited($locked, $this->ranPhaseTwo((string) $locked->id));

                if ($release !== null && $apply) {
                    MotoPipelineRelease::record($locked, $release, 'Ghim theo bản dự án đã chạy trước khi đổi bản mặc định.', 'video:moto-release');
                }

                return $release;
            });

            $this->line("  {$project->id} · ".mb_substr((string) $project->title, 0, 40).' · '.($release === null ? 'đã ghim '.MotoPipelineRelease::of($project) : ($apply ? 'ghim ' : 'sẽ ghim ').$release));
            $pinned += $release === null ? 0 : 1;
        }

        $this->info($pinned === 0 ? 'Không dự án moto nào còn thiếu ghim.' : ($apply ? "Đã ghim {$pinned} dự án." : "{$pinned} dự án sẽ được ghim. Chạy lại với --apply để ghi."));

        return self::SUCCESS;
    }

    private function move(string $projectId, bool $apply, PhaseResolver $resolver): int
    {
        $project = VideoProject::query()->with('article.category')->find($projectId);
        $to = trim((string) $this->option('to'));
        $reason = trim((string) $this->option('reason'));

        if ($project === null || ! $this->moto($project)) {
            $this->error('Không tìm thấy dự án moto này.');

            return self::FAILURE;
        }

        if ($to === '' || $reason === '') {
            $this->error('Cần --to và --reason.');

            return self::FAILURE;
        }

        $result = DB::transaction(function () use ($projectId, $to, $reason, $apply, $resolver): array {
            $locked = VideoProject::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $from = MotoPipelineRelease::of($locked);

            if ($from === $to) {
                return ['from' => $from, 'problems' => [], 'moved' => [], 'change' => null, 'same' => true, 'dna' => null];
            }
            $codes = self::phaseCodes($resolver, $from, $to);
            $rules = static function (string $release) use ($resolver, $codes): array {
                try {
                    return array_combine($codes, array_map(static fn (string $code): ?array => $resolver->rule(MotoContract::WORKFLOW, $release, $code), $codes));
                } catch (\RuntimeException) {
                    return [];
                }
            };
            $busy = VideoPlanningStage::query()->where('project_id', $projectId)
                ->whereIn('stage', MotoPipelineRelease::movableStages())
                ->whereIn('status', [VideoPlanningStageStatus::PENDING->value, VideoPlanningStageStatus::RUNNING->value])
                ->pluck('stage')->unique()->values()->all();
            [$now, $next] = [$rules($from), $rules($to)];
            $ran = VideoPlanningStage::query()->where('project_id', $projectId)->whereNull('input_json->orphan_of_stage_id')->distinct()->pluck('stage')->all();
            $problems = MotoPipelineRelease::moveProblems($locked, $to, $now, $next, $busy, app(DesignApprovalLock::class)->holds($projectId), $ran);
            $moved = array_keys(array_filter($next, static fn (?array $rule, string $code): bool => ($now[$code] ?? null) != $rule, ARRAY_FILTER_USE_BOTH));
            $dna = in_array('phase-2', $moved, true) ? null : VideoPlanningStage::query()->passedDna()->where('project_id', $projectId)->orderByDesc('planning_revision')->value('id');

            return ['from' => $from, 'problems' => $problems, 'moved' => $moved, 'change' => $problems === [] && $apply ? MotoPipelineRelease::record($locked, $to, $reason, 'video:moto-release') : null, 'same' => false, 'dna' => $dna];
        });

        $this->line("Dự án {$projectId} · ".mb_substr((string) $project->title, 0, 40));

        if ($result['same']) {
            $this->info("Dự án đã ở bản {$to} — không ghi gì, lịch sử chuyển giữ nguyên.");

            return self::SUCCESS;
        }

        $this->line("Bản phát hành: {$result['from']} → {$to}");
        $this->line("Lý do: {$reason}");
        $this->line('Phase đổi revision: '.(implode(', ', $result['moved']) ?: 'không phase nào').'.');

        if ($result['dna'] !== null) {
            $this->line("Phase 1 và Phase 2 giữ nguyên revision: DNA đã đạt {$result['dna']} tiếp tục là nguồn của thiết kế, không chạy lại.");
        }

        foreach ($result['problems'] as $problem) {
            $this->error('Dừng: '.$problem);
        }

        if ($result['problems'] !== []) {
            return self::FAILURE;
        }

        $steps = implode(', ', $result['moved']) ?: 'không bước nào';
        $this->info($result['change'] === null
            ? "Chuyển được ({$steps}). Chạy lại với --apply để ghi; các lượt cũ giữ nguyên, lượt mới của các bước này dùng prompt, schema và luật của bản mới."
            : "Đã chuyển lúc {$result['change']['at']} ({$steps}). Các lượt cũ giữ nguyên; không gọi model.");

        if (in_array('phase-3', $result['moved'], true)) {
            $this->warn('Bản thiết kế đang có vẫn là bản của revision cũ: muốn dùng revision Design mới phải chạy lại thiết kế (tính phí); bản vá tay (video:design-revise) chỉ sửa trong hợp đồng mà lượt đã ghim nên không áp cho bản cũ sau khi chuyển.');
        }

        return self::SUCCESS;
    }

    private function moto(VideoProject $project): bool
    {
        return MotoContract::is(config('video.superyacht.contracts.categories')[$project->article?->category?->slug ?? ''] ?? null);
    }

    private function ranPhaseTwo(string $projectId): bool
    {
        return VideoPlanningStage::query()->where('project_id', $projectId)->where('stage', PlanningStageName::DESIGN_DNA->value)->exists();
    }
}
