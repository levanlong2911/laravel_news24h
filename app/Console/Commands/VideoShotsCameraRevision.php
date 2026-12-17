<?php

namespace App\Console\Commands;

use App\Services\Video\ShotWriterService;
use App\Services\Video\Video3DShotService;
use Illuminate\Console\Command;

class VideoShotsCameraRevision extends Command
{
    protected $signature = 'video:shots-camera-revision
        {project : Video project id}
        {patch : Path to the camera revision JSON file: reason, and at least one of camera and composition, each a list of {shot, field, from, to} — camera field one of lens_mm, distance_m, azimuth_deg, vertical_value, aperture_f; composition field one of spatial_relationship, depth_and_framing; from and to the cells as the approved shot plan writes them}
        {--apply : Store the revision as a new run of the shot plan and approve it, when every check passes}
        {--expected= : With --apply, the patch hash of the approved preview}
        {--actor= : With --apply, the id of the admin who approved the change}
        {--search= : Instead of reading the patch file, search camera revisions of these shots (comma list) on the sources in use, print every option with its errors before and after, and write the best option of each shot to the patch path for a preview; nothing is stored, no AI is called}
        {--budget= : With --search, the camera options planned at most per shot}';

    protected $description = 'Preview (or with --apply store and approve) a camera revision of the approved moto shot plan: only the approved numbers of the opening camera change, read again by the schema, codec and checks of the contract the approved run pinned; no model is called and the approved run stays as it is. With --search, find the options first';

    public function handle(ShotWriterService $shotWriterService, Video3DShotService $video3DShotService): int
    {
        if (is_string($this->option('search'))) {
            return $this->search($video3DShotService);
        }

        $apply = (bool) $this->option('apply');
        $expected = $this->option('expected');
        $actor = $this->option('actor');

        if ($apply && (! is_string($expected) || ! is_string($actor))) {
            $this->error('--apply needs --expected=<patch hash> from the approved preview and --actor=<admin id>.');

            return self::FAILURE;
        }

        $path = (string) $this->argument('patch');
        $path = is_file($path) ? $path : base_path($path);

        if (! is_file($path)) {
            $this->error("Revision file not found: {$path}");

            return self::FAILURE;
        }

        try {
            $patch = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->error('Revision file is not valid JSON: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! is_array($patch)) {
            $this->error('Revision file must hold a JSON object.');

            return self::FAILURE;
        }

        $report = $shotWriterService->reviseCamera((string) $this->argument('project'), $patch, $apply, $apply ? $expected : null, $apply ? $actor : null);

        $this->line($apply ? 'Mode: APPLY' : 'Mode: PREVIEW (read-only, nothing written)');
        $this->newLine();

        if ($report['source'] !== null) {
            $this->info('Approved shot plan');

            foreach ($report['source'] as $key => $value) {
                $this->line("  {$key}: {$value}");
            }

            $this->line('  contract: '.($report['prompt'] ?? '—'));
            $this->newLine();
        }

        $this->line('Reason: '.(is_string($patch['reason'] ?? null) ? $patch['reason'] : '—'));
        $this->line('Actor: '.(is_string($actor) ? $actor : '—'));
        $this->newLine();

        if ($report['changes'] !== []) {
            $this->info('Changes of the answer');

            foreach ($report['changes'] as $change) {
                $this->line("  {$change['path']}: {$change['before']} → {$change['after']}");
            }

            $this->newLine();
        }

        if ($report['views'] !== []) {
            $this->info('View of the vehicle the texts name');

            foreach ($report['views'] as $view) {
                $this->line("  {$view['shot']}: ".($view['before'] ?? '—').' → '.($view['after'] ?? '—').($view['phrases'] === [] ? '' : ' ('.implode(', ', $view['phrases']).')'));
            }

            $this->newLine();
        }

        if ($report['check'] !== null) {
            $this->info('Changes of the derived plan');

            foreach ($report['derived_changes'] as $change) {
                $this->line("  {$change['path']}: {$change['before']} → {$change['after']}");
            }

            $this->newLine();
            $this->line('Check: '.$report['check']['verdict'].' · status '.($report['check']['status'] ?? '—').' · '.$report['check']['version']);

            foreach ([...(array) ($report['check']['schema'] ?? []), ...(array) ($report['check']['issues'] ?? [])] as $issue) {
                $this->line('  issue: '.(is_string($issue) ? $issue : json_encode($issue, JSON_UNESCAPED_UNICODE)));
            }

            foreach ((array) ($report['check']['requirements'] ?? []) as $requirement) {
                $this->line('  requirement: '.$requirement);
            }

            $this->line('Content hash: '.($report['content_hash'] ?? '—'));
            $this->line('Derived plan hash: '.($report['derived_hash'] ?? '—'));
            $this->line('Patch hash: '.($report['patch_hash'] ?? '—'));
            $this->newLine();
        }

        if (! in_array($report['reason'], ['preview', 'applied', 'already_applied'], true)) {
            $this->error('Stopped: '.$report['reason']);

            return self::FAILURE;
        }

        if ($report['reason'] === 'preview') {
            if ($report['revision'] !== null) {
                $this->line("Already stored as rev {$report['revision']} ({$report['revision_stage_id']}); applying it again only approves it.");
            }

            $this->info('Run again with --apply --expected='.$report['patch_hash'].' --actor=<admin id> to store it as a new run and approve it.');

            return self::SUCCESS;
        }

        $stored = ($report['reason'] === 'applied' ? 'Stored' : 'Already stored')." as rev {$report['revision']} ({$report['revision_stage_id']})";

        if (! $report['approved']) {
            $this->error("{$stored}, but the selection does not point at it: {$report['approval']}");

            return self::FAILURE;
        }

        $this->info("{$stored}. Approved; the selection points at it.");

        return self::SUCCESS;
    }

    /**
     * Prints the camera options of the shots of --search (Video3DShotService::cameraSearch()) and writes the best option of
     * each shot that has one to the patch path: a camera revision file a preview of this command reads. The whole film is
     * planned again with those options together first; nothing is written when a shot gains a mandatory error.
     */
    private function search(Video3DShotService $video3DShotService): int
    {
        $shots = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('search')))));
        $budget = is_numeric($this->option('budget')) ? max(1, (int) $this->option('budget')) : Video3DShotService::CAMERA_SEARCH_BUDGET;

        if ($shots === []) {
            $this->error('--search needs the shot ids, comma separated.');

            return self::FAILURE;
        }

        $this->line('Mode: SEARCH (read-only, nothing stored, no AI called)');
        $found = $video3DShotService->cameraSearch((string) $this->argument('project'), $shots, $budget);
        $rows = [];
        $changes = [];

        foreach ($found as $shotId => $result) {
            $this->newLine();

            if ($result['blocked'] !== null) {
                $this->error("{$shotId}: not searched, no error count — {$result['tried']}/{$budget} options planned");
                $this->error('  '.$result['blocked']);

                continue;
            }

            $this->info("{$shotId}: ".count($result['before']).' lỗi trước, '.$result['tried'].'/'.$budget.' phương án đã lập'.(isset($result['search']) ? " (cặp {$result['search']['pairs']}, bộ số trùng bỏ qua {$result['search']['reused']}, {$result['search']['elapsed_ms']} ms)" : ''));

            foreach ($result['before'] as $problem) {
                $this->line('  trước: ['.$problem['code'].'] '.($problem['requirement_id'] ?? '').' '.mb_substr((string) ($problem['message'] ?? ''), 0, 160));
            }

            foreach ($result['options'] as $index => $option) {
                $this->line('  #'.($index + 1).' '.implode(', ', array_map(static fn (array $row): string => "{$row['field']} {$row['from']} → {$row['to']}", $option['patch']))
                    .($option['blocked'] !== null ? ' · không lập được: '.mb_substr($option['blocked'], 0, 160) : " · lỗi {$option['errors']} (camera {$option['camera_errors']}) · hết: ".(implode(', ', $option['cleared']) ?: '—').' · mới: '.(implode(', ', $option['added']) ?: '—'))
                    .($option['weakest'] === null ? '' : ' · yếu nhất '.($option['weakest']['requirement_id'] ?? '—').' '.($option['weakest']['passed_frames'] ?? '?').'/'.($option['weakest']['required_frames'] ?? '?').' khung cần (đo '.($option['weakest']['window_frames'] ?? '?').')'));
            }

            if ($result['limit'] !== null) {
                $this->warn('  '.$result['limit']['message']);
            }

            $best = self::bestCameraPatch($result);

            if ($best !== []) {
                $rows = [...$rows, ...$best];
                $changes[$shotId] = $result['options'][0]['changes'];
            }
        }

        if ($rows === []) {
            $this->warn('No option lessens the errors of any shot: no revision file written.');

            return self::SUCCESS;
        }

        $film = $video3DShotService->cameraFilmCheck((string) $this->argument('project'), $changes);
        $this->newLine();
        $this->info("Whole film with the best option of each shot: lỗi {$film['errors']['before']} → {$film['errors']['after']}, thêm {$film['added']}");

        foreach ($film['shots'] as $shotId => $shot) {
            $this->line("  {$shotId}".($shot['changed'] ? ' (đổi camera)' : '').': '.count($shot['before']).' → '.count($shot['after']).($shot['reused'] ? ' · không đổi' : '').($shot['added'] === [] ? '' : ' · thêm: '.implode(', ', $shot['added'])));
        }

        $refusal = self::filmRefusal($film);

        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $path = (string) $this->argument('patch');
        $path = str_starts_with($path, '/') || preg_match('/^[a-z]:[\\\\\/]/i', $path) ? $path : base_path($path);

        $content = json_encode(['reason' => 'Phương án camera tìm bằng code ('.Video3DShotService::CAMERA_SEARCH_VERSION.'): giảm lỗi runtime và không thêm lỗi bắt buộc mới; lập lại cả phim với mọi phương án cùng lúc: lỗi '.$film['errors']['before'].' → '.$film['errors']['after'].'; chưa đo khung render, cần xem trước và duyệt.', 'camera' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $refused = VideoMotoShotCoverage::createFile($path, $content);

        if ($refused !== null) {
            $this->error(match ($refused) {
                'exists' => "{$path} already exists: a search writes only a new file — give a path no run has used.",
                'incomplete' => "The camera revision was NOT written whole to {$path}: the incomplete file this run created was removed.",
                default => "Cannot create the camera revision file {$path}.",
            });

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("Best options written to {$path}: preview it with this command without --search, then approve with --apply.");

        return self::SUCCESS;
    }

    /** @return list<array<string, mixed>> the best planned improvement, only when it adds no mandatory failure */
    private static function bestCameraPatch(array $result): array
    {
        $best = $result['options'][0] ?? null;

        if (! is_array($best) || ! array_key_exists('blocked', $best) || $best['blocked'] !== null
            || ! is_int($best['errors'] ?? null) || $best['errors'] >= count($result['before'] ?? [])
            || ($best['added'] ?? null) !== []) {
            return [];
        }

        return array_values((array) ($best['patch'] ?? []));
    }

    /**
     * @param  array{blocked: ?string, added: int}  $film  Video3DShotService::cameraFilmCheck()
     * @return ?string why the options are not written as one revision; null when the whole film was checked again and no shot gains a mandatory error
     */
    private static function filmRefusal(array $film): ?string
    {
        return match (true) {
            $film['blocked'] !== null => "The whole film could not be checked again with these options, no revision file written: {$film['blocked']}",
            $film['added'] > 0 => 'These options together add mandatory errors to the film, no revision file written.',
            default => null,
        };
    }
}
