<?php

namespace App\Console\Commands;

use App\Models\Video3DBatch;
use App\Services\Video\Video3DBatchService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The run of the whole 3D film of a project from the command line, through the same service as the buttons of the block
 * "Xem trước toàn timeline 3D": prepare (the missing plans made by code), approve the prepared revisions and export, resume,
 * cancel, status. It is also the worker of a batch on this machine where the video queue is off (--work, started hidden in the
 * background by a click) and the scheduled recovery of the batches whose worker stopped (--recover). It calls no model.
 */
class Video3DFilm extends Command
{
    protected $signature = 'video:3d-film
        {project? : id của dự án (uuid)}
        {--prepare : Chuẩn bị toàn bộ: đọc nguồn đã duyệt, kế hoạch và execution dùng lại được, lập bằng code shot còn thiếu, báo cáo bao phủ và vấn đề — không gọi AI, không render}
        {--approve-and-export : Duyệt và xuất toàn bộ: duyệt đúng tập kế hoạch lượt đã chuẩn bị rồi bắt đầu xuất}
        {--resume : Tiếp tục: dùng lại shot đã đạt, dựng lại shot dở hoặc lỗi}
        {--cancel : Hủy lượt: dừng phát việc mới và huỷ các lượt xuất đang chạy}
        {--status : in trạng thái và báo cáo của lượt}
        {--batch= : id của lượt (mặc định lượt mới nhất của dự án)}
        {--work= : chạy các bước của lượt này trên máy này cho tới khi xong hoặc chờ người (tiến trình nền do nút bấm khởi động)}
        {--recover : giao người chạy cho mọi lượt mất tiến trình}';

    protected $description = 'Run the whole 3D film of a project: prepare (plans made by code), approve and export, resume, cancel, status';

    public function handle(Video3DBatchService $batches): int
    {
        if ($this->option('recover')) {
            $this->info('Đã giao người chạy cho '.$batches->recover().' lượt chạy cả phim 3D.');

            return self::SUCCESS;
        }

        $project = (string) $this->argument('project');

        if (! Str::isUuid($project)) {
            $this->error('Cần id dự án (uuid), hoặc --recover.');

            return self::FAILURE;
        }

        $work = $this->option('work');

        if (is_string($work) && $work !== '') {
            if (! Str::isUuid($work)) {
                $this->error('--work phải là id của lượt (uuid).');

                return self::FAILURE;
            }

            $status = $batches->work($work);
            Log::info('video:3d-film: the worker of the batch stopped', ['batch_id' => $work, 'status' => $status]);
            $this->info('Người chạy dừng ở trạng thái '.$status.'.');

            return self::SUCCESS;
        }

        try {
            $batch = match (true) {
                (bool) $this->option('prepare') => $batches->prepare((string) $batches->start($project, (string) Str::uuid(), null)->id),
                (bool) $this->option('approve-and-export') => $this->approve($batches, $project),
                (bool) $this->option('resume') => $batches->resume($project, $this->batchId($batches, $project), null),
                (bool) $this->option('cancel') => $batches->cancel($project, $this->batchId($batches, $project)),
                default => null,
            };
            $report = $batches->report($project, $batch === null ? $this->batchId($batches, $project) : (string) $batch->id);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->show($report);

        return self::SUCCESS;
    }

    /**
     * @return Video3DBatch the batch after its prepared set was approved and its worker started: the set the batch shows now is the one approved, as the page showing it would send it
     */
    private function approve(Video3DBatchService $batches, string $project): Video3DBatch
    {
        $report = $batches->report($project, $this->batchId($batches, $project));

        return $batches->approveAndExport($project, $report['id'], $report['lock_version'], $report['refs'], null);
    }

    /**
     * @throws RuntimeException when the project has no batch
     */
    private function batchId(Video3DBatchService $batches, string $project): string
    {
        $given = $this->option('batch');

        if (is_string($given) && $given !== '') {
            return $given;
        }

        return (string) ($batches->latest($project)?->id ?? throw new RuntimeException('Dự án chưa có lượt chạy cả phim 3D nào — chạy với --prepare trước.'));
    }

    /**
     * @param  array<string, mixed>  $report  Video3DBatchService::report()
     */
    private function show(array $report): void
    {
        $this->line(Video3DBatchService::LABEL.' '.$report['id'].' · '.$report['label'].' ('.$report['status'].') · phiên bản '.$report['lock_version']);
        $this->line($report['message']);

        if (is_array($report['coverage'])) {
            $coverage = $report['coverage'];
            $this->line(($coverage['format'] ?? null) === Video3DBatchService::COVERAGE
                ? 'Bao phủ: '.$coverage['covered_shots'].'/'.$coverage['shots'].' shot · '.$coverage['executed_actions'].'/'.$coverage['actions'].' action nguồn · '.$coverage['mapped_segments'].'/'.$coverage['segments'].' đoạn có ánh xạ · '.$coverage['executed_segments'].'/'.$coverage['segments'].' đoạn đã thực thi · '.$coverage['dropped_actions'].' action bị bỏ hoặc không thực hiện'
                : 'Bao phủ: '.$coverage['shots'].' shot · '.$coverage['steps'].' step · '.$coverage['covered_pairs'].'/'.$coverage['pairs'].' cặp actor–step · '.$coverage['covered_events'].'/'.$coverage['events'].' event');
        }

        if (is_array($report['planning'] ?? null)) {
            $this->line('Lập bằng code: '.$report['planning']['done'].'/'.count((array) $report['planning']['shots']).' shot đã thử · '.($report['planning']['succeeded'] ?? 0).'/'.count((array) $report['planning']['shots']).' lập thành công · '.implode(', ', array_map(static fn (array $shot): string => $shot['shot_id'].' '.$shot['status'], (array) $report['planning']['shots'])));
        }

        $this->table(['Shot', 'Nhu cầu', 'Kế hoạch', 'Xuất', 'Lượt xuất', 'Dùng lại'], array_map(static fn (array $shot): array => [
            $shot['shot_id'],
            $shot['state'],
            $shot['plan'] === null ? '—' : 'bản '.$shot['plan']['revision'].' ('.$shot['plan']['status'].')',
            (string) ($shot['run']['status'] ?? '—'),
            is_string($shot['run']['render_id'] ?? null) ? substr($shot['run']['render_id'], 0, 8) : '—',
            ($shot['run']['reused'] ?? false) ? 'có' : '',
        ], $report['shots']));

        if ($report['problems'] !== []) {
            $this->table(['Shot', 'Step', 'Actor', 'Event', 't_ms', 'Mã', 'Nội dung'], array_map(static fn (array $problem): array => [
                $problem['shot_id'] ?? '—', $problem['step_id'] ?? '—', $problem['actor'] ?? '—', implode(',', $problem['event_ids']) ?: '—',
                $problem['t_ms'] ?? '—', $problem['code'].($problem['severity'] === 'warning' ? ' (cảnh báo)' : ''), $problem['message'],
            ], $report['problems']));
        }

        if (is_array($report['layers'])) {
            foreach ($report['layers'] as $name => $layer) {
                $this->line('Lớp '.$name.': '.match ($layer['ok']) { true => 'đạt', false => 'chưa đạt', default => 'chờ người duyệt' });
            }
        }
    }
}
