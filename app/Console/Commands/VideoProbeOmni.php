<?php

namespace App\Console\Commands;

use App\Enums\DesignImageStatus;
use App\Models\VideoArtifact;
use App\Models\VideoDesignImage;
use App\Repositories\Interfaces\VideoArtifactRepositoryInterface;
use App\Services\Video\LocationSourceService;
use App\Services\Video\MotoClipPlanService;
use App\Services\Video\MotoClipVideo3DService;
use App\Video\Media\FfmpegRunner;
use App\Video\Media\GeminiOmniVideoClient;
use App\Video\Media\MediaProbe;
use App\Video\Media\VideoModelRegistry;
use App\Video\Moto\MotoClipPlanBuilder;
use App\Video\Moto\MotoContract;
use App\Video\Render\Video\SceneClipDispatchService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class VideoProbeOmni extends Command
{
    public const TASK = 'film_segment';

    public const SUBMITTING = 'submitting';

    public const SUBMITTED = 'submitted';

    public const AMBIGUOUS = 'ambiguous';

    public const SUBMIT_FAILED = 'submit_failed';

    public const POLL_STOPPED = 'poll_stopped';

    public const DOWNLOAD_FAILED = 'download_failed';

    public const MEASURE_FAILED = 'measure_failed';

    public const MEASURED = 'measured';

    /** @var list<string> */
    private const RESUMABLE = [self::SUBMITTED, self::POLL_STOPPED, self::DOWNLOAD_FAILED];

    /** @var list<string> the keys under which an answer of the provider gives a temporary address of a file; a record of a run keeps none of them */
    private const TEMPORARY_URIS = ['uri', 'video_uri', 'downloadUri', 'download_uri'];

    /** @var array<string, string> by pattern, what a string of an answer of the provider keeps in place of a temporary address or a credential: the scheme and the host of an address, the name of a parameter or a header, never its value */
    private const SECRETS = [
        '~\b((?:https?|gs)://[^/\s"\'<>?#]+)[^\s"\'<>]*~i' => '$1/[da luoc dia chi tam]',
        '~\b(key|api_key|access_token|token|signature|x-goog-signature|x-goog-credential|upload_id)=[^\s&"\'<>]+~i' => '$1=[da luoc]',
        '~\b(Bearer|x-goog-api-key:?)\s+[^\s"\',;<>]+~i' => '$1 [da luoc]',
        '~\bAIza[0-9A-Za-z_\-]{35}~' => '[da luoc khoa]',
    ];

    /** @var list<string> */
    private const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** @var int the shortest clip Omni makes, in seconds, as its model card and guide give it */
    private const MIN_SECONDS = 3;

    /** @var array<string, array{0: int, 1: int}> the fewest and the most images each task this command can send takes; edit and extend need a video this option cannot give */
    private const TASK_IMAGES = ['text_to_video' => [0, 0], 'image_to_video' => [1, 2], 'reference_to_video' => [1, 6]];

    protected $signature = 'video:probe-omni
        {--group=film_segment : Nhom model trong registry: film_segment hoac scene_clip}
        {--model= : Id model trong nhom (vd gemini:gemini-omni-1.2-flash); mac dinh la model mac dinh cua nhom}
        {--duration= : So giay gui qua response_format.duration; mac dinh theo model, phai nam trong capability}
        {--resolution= : Do phan giai; mac dinh theo model, phai nam trong capability}
        {--aspect= : Ty le khung; mac dinh theo model, phai nam trong capability}
        {--task= : Task gui di (text_to_video, image_to_video, reference_to_video, edit, extend) hoac none de khong gui task; mac dinh theo model}
        {--project= : Du an so huu moi anh tham chieu}
        {--artifact=* : Artifact anh DA DUYET gui lam tham chieu, dung thu tu gui}
        {--prompt-file= : File prompt UTF-8, gui nguyen van}
        {--send : Goi API that — tinh tien}
        {--expect= : Hash request da xem o lan chay khong --send; bat buoc khi --send}
        {--repeat : Cho gui lai mot request da tung do xong — tinh tien them lan nua}
        {--resume= : Ho so luot thu da gui; chi poll va tai, khong bao gio gui lai}
        {--save-sent : Luu ban anh se gui API ra dia de duyet bang mat; khong gui gi}
        {--extend-from= : Ho so luot nguon da do xong; gui Extend tu interaction cua no}
        {--frame-from= : Ho so luot nguon da do xong; them khung cuoi cua video nguon lam anh tham chieu}
        {--shot= : Shot (SCnn_SHnn) cua --project: gui Video tham chieu 3D da chon cua shot cung cac anh da chon theo dung thu tu de tao video moi; can --group=scene_clip, --model, --task=reference_to_video, --duration}
        {--poll-seconds=5 : Khoang cach giua hai lan hoi trang thai file}
        {--poll-limit=120 : So lan hoi toi da truoc khi dung}';

    protected $description = 'Xem truoc (mac dinh) hoac gui MOT request Omni de do hop dong: do dai, kich thuoc, am thanh, gia';

    public function handle(GeminiOmniVideoClient $client, VideoModelRegistry $registry, MediaProbe $probe, FfmpegRunner $ffmpeg): int
    {
        if ((string) $this->option('resume') !== '') {
            return $this->resume($client, $probe, (string) $this->option('resume'));
        }

        if ((string) $this->option('shot') !== '') {
            return $this->shotRun($client, $registry, $probe);
        }

        [$entry, $settings, $problem] = $this->settings($registry);

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        if ((string) $this->option('extend-from') !== '' && (string) $this->option('task') !== '') {
            $this->error('--extend-from luon gui task extend — bo --task, khong doi task ngam.');

            return self::FAILURE;
        }

        $extendFrom = null;
        $frameFrom = null;

        foreach (['extend-from' => true, 'frame-from' => false] as $option => $needsStore) {
            if ((string) $this->option($option) === '') {
                continue;
            }

            [$source, $problem] = $this->sourceRun((string) $this->option($option), $needsStore);

            if ($problem !== null) {
                $this->error('--'.$option.': '.$problem);

                return self::FAILURE;
            }

            $option === 'extend-from' ? $extendFrom = $source : $frameFrom = $source;
        }

        [$images, $problem] = $this->images((string) $this->option('project'), (array) $this->option('artifact'), $entry,
            $extendFrom !== null || $frameFrom !== null);

        if ($problem === null && $frameFrom !== null) {
            [$frame, $problem] = $this->frame($ffmpeg, $frameFrom, count($images));
            $images = $frame === null ? $images : [...$images, $frame];
        }

        if ($problem === null && count($images) > (int) $entry['controls']['max_reference_images']) {
            $problem = 'Toi da '.$entry['controls']['max_reference_images'].' anh moi request, dang co '.count($images).'.';
        }

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $promptFile = (string) $this->option('prompt-file');
        $prompt = is_file($promptFile) ? trim((string) file_get_contents($promptFile)) : '';

        if ($prompt === '') {
            $this->error('Can --prompt-file tro toi mot file prompt khong rong.');

            return self::FAILURE;
        }

        if ($extendFrom === null && $settings['task'] !== null) {
            [$fewest, $most] = self::TASK_IMAGES[$settings['task']];

            if (count($images) < $fewest || count($images) > $most) {
                $this->error(sprintf('Task %s can %s anh, dang co %d — chua gui gi. Doi --artifact hoac dung --task=none de prompt tu chon che do.',
                    $settings['task'], $fewest === $most ? 'dung '.$fewest : 'tu '.$fewest.' den '.$most, count($images)));

                return self::FAILURE;
            }
        }

        $sentBytes = array_sum(array_map(static fn (array $image): int => (int) $image['sent']['bytes'], $images));

        if ($sentBytes > (int) config('video.omni.max_reference_bytes')) {
            $this->error(sprintf('Tong anh thuc gui %.1f MB vuot gioi han cua ung dung %.1f MB (video.omni.max_reference_bytes) — chua gui gi.',
                $sentBytes / 1048576, (int) config('video.omni.max_reference_bytes') / 1048576));

            return self::FAILURE;
        }

        $output = ['aspect_ratio' => $settings['aspect_ratio'], 'resolution' => $settings['resolution']]
            + ($settings['duration'] === null ? [] : ['duration' => $settings['duration']]);
        $sent = array_map(static fn (array $image): array => ['mime' => $image['mime'], 'base64' => $image['base64']], $images);
        $payload = $extendFrom === null
            ? GeminiOmniVideoClient::payload(['model' => $entry['model'], 'controls' => ['task' => $settings['task']]], $sent, $prompt, $output)
            : GeminiOmniVideoClient::extendPayload($entry, (string) $extendFrom['interaction_id'], $sent, $prompt, $output);
        $payloadJson = (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $requestHash = hash('sha256', $payloadJson);
        $task = $payload['generation_config']['video_config']['task'] ?? null;
        $seconds = intdiv($settings['expected']['duration_ms'], 1000);
        $summary = [
            'group' => $settings['group'],
            'model' => $entry['model'],
            'model_id' => $entry['id'],
            'api_version' => $entry['api_version'],
            'endpoint' => 'POST '.config('video.gemini.base_url').'/'.$entry['api_version'].'/'.VideoModelRegistry::INTERACTIONS,
            'mode' => $extendFrom === null ? 'generate' : 'extend',
            'task' => $task,
            'task_sent' => $task !== null,
            'store' => $payload['store'],
            'extend_from' => $extendFrom,
            'frame_from' => $frameFrom,
            'output' => $payload['response_format'],
            'expected' => $settings['expected'],
            'images' => array_map(static fn (array $image): array => array_diff_key($image, ['base64' => true, 'mime' => true]), $images),
            'reference_policy' => (array) config('video.omni.reference'),
            'sent_image_bytes' => $sentBytes,
            'prompt' => $prompt,
            'payload_bytes' => strlen($payloadJson),
            'estimate' => $this->estimate($entry, $settings['resolution'], $seconds, $extendFrom !== null),
            'request_sha256' => $requestHash,
        ];

        $this->line((string) json_encode($summary, self::JSON_FLAGS));
        $this->line(sprintf('Model %s · %s · %s · %d giay · task: %s', $entry['id'], $settings['aspect_ratio'], $settings['resolution'], $seconds, $task ?? 'khong gui (prompt tu chon che do)'));

        foreach ($summary['images'] as $image) {
            $this->line(sprintf('  Anh %d: %s (%s) goc %dx%d %s %.2f MB -> gui %dx%d %s %.2f MB, %s',
                $image['order'] + 1, $image['image_code'] ?? $image['kind'], $image['artifact_id'] ?? ($image['source_record'] ?? '-'),
                (int) ($image['original']['width'] ?? 0), (int) ($image['original']['height'] ?? 0), $image['original']['mime'] ?? '?', ((int) ($image['original']['bytes'] ?? 0)) / 1048576,
                (int) $image['sent']['width'], (int) $image['sent']['height'], $image['sent']['mime'], ((int) $image['sent']['bytes']) / 1048576,
                ($image['transform']['type'] ?? 'none') === 'none' ? 'giu nguyen' : 'thu nho/nen JPEG, khong crop'));
        }

        $this->line(sprintf('JSON gui di %.2f MB (sau base64). Muc tieu do: %d ms, %dx%d.', strlen($payloadJson) / 1048576, $settings['expected']['duration_ms'], $settings['expected']['width'], $settings['expected']['height']));
        $summary['estimate']['usd'] === null
            ? $this->warn('Chi phi: '.$summary['estimate']['basis'].'.')
            : $this->warn(sprintf('Chi phi uoc tinh ~ $%.3f (%s).', $summary['estimate']['usd'], $summary['estimate']['basis']));

        if ($this->option('save-sent') && ! $this->saveSent($images)) {
            return self::FAILURE;
        }

        if (! $this->option('send')) {
            $this->info('Chi xem truoc — chua gui gi. Gui that: them --send --expect='.$requestHash);

            return self::SUCCESS;
        }

        if (! hash_equals($requestHash, (string) $this->option('expect'))) {
            $this->error('--expect khong khop hash request vua dung — chua gui gi. Chay lai khong --send de xem ban hien tai.');

            return self::FAILURE;
        }

        $lock = $this->lock($requestHash);

        if ($lock === null) {
            $this->error('Dang co tien trinh khac gui cung request nay, hoac khong tao duoc khoa — chua gui gi.');

            return self::FAILURE;
        }

        try {
            $blocker = $this->earlierRun($requestHash);

            if ($blocker !== null) {
                $this->error($blocker);

                return self::FAILURE;
            }

            $file = $this->recordPath();
            $record = [
                'captured_at' => now()->toIso8601String(),
                'status' => self::SUBMITTING,
                'video_path' => trim((string) config('video.omni.canary_path'), '/').'/'.basename($file, '.json').'.mp4',
                'request' => $summary,
            ];

            if (! $this->write($file, $record)) {
                $this->error('Khong ghi duoc ho so luot thu '.$file.' — chua gui gi.');

                return self::FAILURE;
            }

            return $this->submitRecorded($client, $probe, $entry, $payload, $file, $record);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $payload  the body sent once
     * @param  array<string, mixed>  $record  the record of the run, already written as submitting
     * @return int the one paid request of a run: sent once, its answer written to the record before anything else, then polled, downloaded and measured (collect()); an answer that is not clear is never sent again
     */
    private function submitRecorded(GeminiOmniVideoClient $client, MediaProbe $probe, array $entry, array $payload, string $file, array $record): int
    {
        $startedAt = microtime(true);
        $submit = $client->submit($entry, $payload);
        $record['submit_seconds'] = round(microtime(true) - $startedAt, 1);
        $record['submit'] = $this->plain($submit);
        $record['interaction_id'] = is_string($submit['response']['id'] ?? null) ? $submit['response']['id'] : null;
        $record['status'] = match (true) {
            $submit['ok'] => self::SUBMITTED,
            $submit['ambiguous'] => self::AMBIGUOUS,
            default => self::SUBMIT_FAILED,
        };

        if (! $this->write($file, $record)) {
            $this->error('Da gui nhung KHONG ghi duoc ho so '.$file.'. Ket qua: '.json_encode($record['submit'], JSON_UNESCAPED_SLASHES)
                .' — giu dong nay, khong gui lai.');

            return self::FAILURE;
        }

        $this->line('Ho so: '.$file);

        if (! $submit['ok']) {
            $this->error(($submit['ambiguous'] ? 'KET QUA CHUA RO — khong gui lai, kiem tra tay. ' : 'Gui that bai: ').$record['submit']['error']);

            return self::FAILURE;
        }

        return $this->collect($client, $probe, $entry, $file, $record);
    }

    /**
     * @return int the run of --shot: one new Omni video made from the 3D motion reference video the shot chose and the reference images it chose, in their order (GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION). Without --send nothing is uploaded: it prints what would be sent and the hash to approve. With --send and the approved hash the source is read strictly again, the video goes up through the Files API, the body is compared with what was approved, and one request is sent
     */
    private function shotRun(GeminiOmniVideoClient $client, VideoModelRegistry $registry, MediaProbe $probe): int
    {
        $projectId = (string) $this->option('project');
        $shotId = (string) $this->option('shot');

        foreach (['extend-from', 'frame-from'] as $option) {
            if ((string) $this->option($option) !== '') {
                $this->error('--shot khong di cung --'.$option.' — chua gui gi.');

                return self::FAILURE;
            }
        }

        if ($projectId === '' || (string) $this->option('model') === '' || (string) $this->option('group') !== SceneClipDispatchService::TASK
            || (string) $this->option('task') !== MotoContract::REFERENCE_TO_VIDEO || (string) $this->option('duration') === '') {
            $this->error('--shot can --project, --group='.SceneClipDispatchService::TASK.', --model, --task='.MotoContract::REFERENCE_TO_VIDEO.' va --duration ghi ro — khong lay mac dinh, chua gui gi.');

            return self::FAILURE;
        }

        [$entry, $settings, $problem] = $this->settings($registry);
        $promptFile = (string) $this->option('prompt-file');
        $prompt = is_file($promptFile) ? trim((string) file_get_contents($promptFile)) : '';
        $problem ??= $prompt === '' ? 'Can --prompt-file tro toi mot file prompt khong rong.' : null;

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $generated = (int) $settings['expected']['duration_ms'];
        [$source, $problem] = $this->shotSource($projectId, $shotId, $entry, $generated, $probe);

        if ($problem !== null) {
            $this->error($problem.' — chua gui gi.');

            return self::FAILURE;
        }

        $images = $source['images'];
        $video = $source['video'];
        $sentBytes = array_sum(array_map(static fn (array $image): int => (int) $image['sent']['bytes'], $images));
        $approved = [
            'version' => GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION,
            'project_id' => $projectId,
            'shot_id' => $shotId,
            'source_video' => ['render_id' => $video['render_id'], 'report_sha256' => $video['report_sha256'], 'sha256' => $video['sha256'], 'sent_sha256' => $video['sha256'], 'bytes' => $video['bytes'], 'mime' => $video['mime']],
            'images' => array_map(static fn (array $image): array => ['position' => $image['order'], 'artifact_id' => $image['artifact_id'], 'kind' => $image['kind'], 'role' => $image['role'], 'usage' => $image['usage'], 'target' => $image['target'], 'sha256' => $image['original']['sha256'], 'sent_sha256' => $image['sent']['sha256'], 'sent_mime' => $image['sent']['mime']], $images),
            'prompt' => $prompt,
            'model' => $entry['model'],
            'api_version' => $entry['api_version'],
            'task' => $settings['task'],
            'timing' => $source['timing'],
            'aspect_ratio' => $settings['aspect_ratio'],
            'resolution' => $settings['resolution'],
            'response_duration' => $settings['duration'],
            'audio_policy' => $source['audio_policy'],
        ];
        $requestHash = hash('sha256', (string) json_encode($approved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $seconds = intdiv($generated, 1000);
        $summary = [
            'group' => $settings['group'],
            'model' => $entry['model'],
            'model_id' => $entry['id'],
            'api_version' => $entry['api_version'],
            'endpoint' => 'POST '.config('video.gemini.base_url').'/'.$entry['api_version'].'/'.VideoModelRegistry::INTERACTIONS,
            'mode' => 'reference_video',
            'payload_version' => GeminiOmniVideoClient::REFERENCE_VIDEO_PAYLOAD_VERSION,
            'task' => $settings['task'],
            'task_sent' => true,
            'store' => true,
            'shot' => ['project_id' => $projectId, 'shot_id' => $shotId],
            'source_video' => $approved['source_video'] + ['measured' => $video['measured'], 'delivery' => GeminiOmniVideoClient::VIDEO_FILES_API],
            'timing' => $source['timing'],
            'output' => ['type' => 'video', 'aspect_ratio' => $settings['aspect_ratio'], 'resolution' => $settings['resolution'], 'duration' => $settings['duration'], 'delivery' => 'uri'],
            'expected' => $settings['expected'],
            'images' => array_map(static fn (array $image): array => array_diff_key($image, ['base64' => true, 'mime' => true]), $images),
            'reference_policy' => (array) config('video.omni.reference'),
            'sent_image_bytes' => $sentBytes,
            'audio_policy' => $source['audio_policy'],
            'prompt' => $prompt,
            'estimate' => $this->estimate($entry, $settings['resolution'], $seconds, false),
            'approved' => array_diff_key($approved, ['prompt' => true]),
            'request_sha256' => $requestHash,
        ];

        $this->line((string) json_encode($summary, self::JSON_FLAGS));
        $this->line(sprintf('Model %s · %s · %s · task %s · shot %s', $entry['id'], $settings['aspect_ratio'], $settings['resolution'], $settings['task'], $shotId));
        $this->line(sprintf('  T (noi dung) %d ms · R (video tham chieu thuc gui) %d ms, do duoc %d ms, khong dem · G (yeu cau tao) %d ms · dung trong phim [0, %d) ms',
            $source['timing']['content_ms'], $source['timing']['reference_ms'], (int) $video['measured']['duration_ms'], $generated, $source['timing']['content_ms']));
        $this->line(sprintf('  Video: luot 3D %s, %s, %.2f MB, sha256 %s, bao cao 3D %s', substr((string) $video['render_id'], 0, 8), $video['mime'], $video['bytes'] / 1048576, $video['sha256'], (string) $video['report_sha256']));

        foreach ($images as $image) {
            $this->line(sprintf('  Image %d: %s · %s%s (%s) goc %s %.2f MB -> gui %dx%d %s %.2f MB, %s',
                $image['order'] + 1, $image['kind'], $image['role'], $image['target'] === null ? '' : ' · '.json_encode($image['target'], JSON_UNESCAPED_UNICODE), $image['artifact_id'],
                $image['original']['mime'], $image['original']['bytes'] / 1048576, (int) $image['sent']['width'], (int) $image['sent']['height'], $image['sent']['mime'], $image['sent']['bytes'] / 1048576,
                ($image['transform']['type'] ?? 'none') === 'none' ? 'giu nguyen' : 'thu nho/nen JPEG, khong crop'));
        }

        $summary['estimate']['usd'] === null
            ? $this->warn('Chi phi: '.$summary['estimate']['basis'].'.')
            : $this->warn(sprintf('Chi phi phan video uoc tinh ~ $%.3f (%s); chua gom phi dau vao.', $summary['estimate']['usd'], $summary['estimate']['basis']));

        if ($this->option('save-sent') && ! $this->saveSent($images)) {
            return self::FAILURE;
        }

        if (! $this->option('send')) {
            $this->info('Chi xem truoc — chua upload, chua gui gi. Gui that: them --send --expect='.$requestHash);

            return self::SUCCESS;
        }

        if (! hash_equals($requestHash, (string) $this->option('expect'))) {
            $this->error('--expect khong khop ma duyet cua luot vua dung — chua upload, chua gui gi. Chay lai khong --send de xem ban hien tai.');

            return self::FAILURE;
        }

        $lock = $this->lock($requestHash);

        if ($lock === null) {
            $this->error('Dang co tien trinh khac gui cung request nay, hoac khong tao duoc khoa — chua gui gi.');

            return self::FAILURE;
        }

        try {
            $blocker = $this->earlierRun($requestHash);

            if ($blocker !== null) {
                $this->error($blocker);

                return self::FAILURE;
            }

            $references = app(MotoClipVideo3DService::class);
            $refusal = $references->refusal($projectId, $shotId, $video['pin']);

            if ($refusal !== null) {
                $this->error($refusal['message'].' — chua upload, chua gui gi.');

                return self::FAILURE;
            }

            $bytes = $references->pinnedBytes($video['pin'])['bytes'];
            $file = $this->recordPath();
            $record = [
                'captured_at' => now()->toIso8601String(),
                'status' => self::SUBMITTING,
                'video_path' => trim((string) config('video.omni.canary_path'), '/').'/'.basename($file, '.json').'.mp4',
                'request' => $summary,
            ];

            if (! $this->write($file, $record)) {
                $this->error('Khong ghi duoc ho so luot thu '.$file.' — chua gui gi.');

                return self::FAILURE;
            }

            $files = (array) config('video.omni.files');
            $uploaded = $client->uploadVideo($entry, $bytes, (string) $video['mime'], 'moto-3d-reference-'.$video['render_id']);
            $active = $uploaded['ok']
                ? $client->waitForActive($entry, (string) $uploaded['name'], (int) ($files['active_timeout_seconds'] ?? 300), (int) ($files['poll_interval_ms'] ?? 2000), (int) ($files['expiry_margin_seconds'] ?? 600))
                : $uploaded;
            $record['upload'] = self::plain(['ok' => (bool) $active['ok'], 'name' => $uploaded['name'] ?? null, 'state' => $active['state'] ?? null, 'expires_at' => $active['expires_at'] ?? null, 'code' => $active['code'] ?? null, 'error' => $active['error'] ?? null]);
            $payload = $active['ok'] ? GeminiOmniVideoClient::referenceVideoPayload($entry, ['mime' => (string) $video['mime'], 'uri' => (string) $active['uri']], array_map(static fn (array $image): array => ['mime' => $image['mime'], 'base64' => $image['base64']], $images), $prompt,
                ['aspect_ratio' => $settings['aspect_ratio'], 'resolution' => $settings['resolution'], 'duration' => (string) $settings['duration']], $settings['task']) : null;
            $mismatch = $payload === null ? 'Files API khong nhan video tham chieu: '.$record['upload']['error'] : self::payloadProblem($payload, $approved);

            if ($mismatch !== null) {
                $record['status'] = self::SUBMIT_FAILED;
                $record['submit'] = ['ok' => false, 'ambiguous' => false, 'error' => $mismatch];
                $this->save($file, $record);
                $this->error($mismatch.' — chua tao tac vu nao, khong phat sinh phi video. Ho so: '.$file);

                return self::FAILURE;
            }

            $this->save($file, $record);

            return $this->submitRecorded($client, $probe, $entry, $payload, $file, $record);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param  array<string, mixed>  $entry  the registry entry of the model
     * @param  int  $generated  the length the request asks for (G), in ms
     * @return array{0: ?array{video: array<string, mixed>, images: list<array<string, mixed>>, timing: array{content_ms: int, reference_ms: int, generated_ms: int}, audio_policy: string}, 1: ?string} what the shot sends as its settings and its clip plan stand now — the 3D motion reference video it chose, read and measured, with the hash of its capture report, and the reference images it chose in their order — or why it cannot be sent: the shot is not in the plan or is not made from a 3D video, its reference or its images are blocked, --artifact names another list, the file does not pass the rules of an Omni reference video (referenceVideoProblem()), or an image cannot be read
     */
    private function shotSource(string $projectId, string $shotId, array $entry, int $generated, MediaProbe $probe): array
    {
        try {
            $preview = app(MotoClipPlanService::class)->preview($projectId);
        } catch (\RuntimeException $e) {
            return [null, 'Khong doc duoc ke hoach clip cua du an: '.$e->getMessage()];
        }

        $clip = collect((array) $preview['plan']['clips'])->firstWhere('shot_id', $shotId);
        $input = (array) ($preview['inputs'][$shotId] ?? []);
        $reference = $input['video_3d']['reference'] ?? null;

        if (! is_array($clip) || ! array_key_exists('video_3d', $input)) {
            return [null, 'Shot '.$shotId.' khong co trong ke hoach clip, hoac thiet lap cua shot khong lam clip tu Video tham chieu 3D'];
        }

        if (is_array($input['video_3d']['blocked'] ?? null) || ! is_array($reference)) {
            return [null, (string) ($input['video_3d']['blocked']['message'] ?? 'Shot '.$shotId.' chua chon Video tham chieu chuyen dong da duyet')];
        }

        if (is_array($input['blocked'] ?? null)) {
            return [null, (string) $input['blocked']['message']];
        }

        $planned = array_values((array) ($input['images'] ?? []));
        $ids = array_map(static fn (array $image): string => (string) $image['artifact_id'], $planned);
        $given = array_values(array_filter(array_map('trim', (array) $this->option('artifact')), static fn (string $id): bool => $id !== ''));
        [$fewest, $most] = self::TASK_IMAGES[MotoContract::REFERENCE_TO_VIDEO];
        $most = min($most, (int) $entry['controls']['max_reference_images']);

        if ($given !== [] && $given !== $ids) {
            return [null, '--artifact khong khop cac anh da chon cua shot theo dung thu tu ('.implode(', ', $ids).')'];
        }

        if (count($ids) < $fewest || count($ids) > $most) {
            return [null, sprintf('Shot %s gui %d anh tham chieu, model nhan tu %d den %d anh — khong anh nao bi bo tu dong', $shotId, count($ids), $fewest, $most)];
        }

        $references = app(MotoClipVideo3DService::class);
        $pin = array_intersect_key($reference, array_flip(['render_id', 'plan', 'model', 'artifact'])) + ['report_sha256' => $reference['report_sha256'] ?? null];

        try {
            $file = $references->pinnedBytes($pin);
        } catch (\RuntimeException $e) {
            return [null, $e->getMessage()];
        }

        $measured = $probe->inspect($file['local_path']);
        $content = (int) $clip['content_duration_ms'];
        $problem = self::referenceVideoProblem((array) config('video.omni.reference_video'), $content, $generated, $measured['ok'] ? (int) $measured['duration_ms'] : null, (string) $reference['artifact']['mime']);

        if ($problem !== null) {
            return [null, 'Shot '.$shotId.': Video tham chieu chuyen dong '.$problem];
        }

        $artifacts = app(VideoArtifactRepositoryInterface::class)->findOwnedArtifactsByIds($projectId, $ids)->keyBy(static fn (VideoArtifact $artifact): string => (string) $artifact->id);
        $images = [];

        foreach ($planned as $order => $row) {
            $artifact = $artifacts->get((string) $row['artifact_id']);

            if ($artifact === null || ! hash_equals((string) $row['sha256'], (string) $artifact->sha256)) {
                return [null, 'Anh '.$row['artifact_id'].' cua shot khong con thuoc du an hoac khac hash da chon'];
            }

            [$image, $problem] = $this->sentImage($artifact, $order, ['kind' => (string) $row['kind'], 'artifact_id' => (string) $artifact->id, 'image_code' => $row['image_code'] ?? null, 'role' => (string) ($row['role'] ?? ''), 'usage' => (string) ($row['usage'] ?? ''), 'target' => $row['target'] ?? null]);

            if ($problem !== null) {
                return [null, $problem];
            }

            $images[] = $image;
        }

        return [[
            'video' => [
                'render_id' => (string) $reference['render_id'],
                'report_sha256' => $reference['report_sha256'] ?? null,
                'sha256' => (string) $reference['artifact']['sha256'],
                'bytes' => strlen($file['bytes']),
                'mime' => (string) $reference['artifact']['mime'],
                'measured' => array_intersect_key($measured, array_flip(['duration_ms', 'width', 'height', 'video_count', 'audio_count'])),
                'pin' => $pin,
            ],
            'images' => $images,
            'timing' => ['content_ms' => $content, 'reference_ms' => $content, 'generated_ms' => $generated],
            'audio_policy' => (string) $clip['audio_policy'],
        ], null];
    }

    /**
     * @param  array{max_source_ms?: int, source_duration_tolerance_ms?: int, source_mime?: string}  $rules  video.omni.reference_video
     * @param  int  $content  the length of the approved content of the shot (T), which is the planned length of the reference video sent as it is (R = T), in ms
     * @param  int  $generated  the length of the new video asked for (G), in ms
     * @param  ?int  $measured  the length ffprobe measures of the file, null when it could not be measured
     * @return ?string why Omni is not sent the file as a reference video: rules that are not configured, content longer than the video asked for, or what MotoClipPlanBuilder::sourceVideoProblem() finds — a file that is not measured, longer than the most Omni takes of a reference video (never widened by the tolerance), off the content beyond the tolerance, or of another type; null when it is sent as it is, never padded and never cut
     */
    public static function referenceVideoProblem(array $rules, int $content, int $generated, ?int $measured, ?string $mime): ?string
    {
        if (! is_int($rules['max_source_ms'] ?? null) || ! is_int($rules['source_duration_tolerance_ms'] ?? null) || ! is_string($rules['source_mime'] ?? null)) {
            return 'chua co quy tac video tham chieu cua Omni (video.omni.reference_video)';
        }

        if ($content < 1 || $content > $generated) {
            return sprintf('co noi dung %d ms, dai hon video %d ms yeu cau tao', $content, $generated);
        }

        if ($content > $rules['max_source_ms']) {
            return sprintf('co noi dung %d ms, vuot %d ms Omni nhan cua mot video tham chieu — khong cat mat hanh dong', $content, $rules['max_source_ms']);
        }

        return MotoClipPlanBuilder::sourceVideoProblem(['source_video' => ['duration_ms' => $content, 'duration_tolerance_ms' => $rules['source_duration_tolerance_ms'], 'max_duration_ms' => $rules['max_source_ms'], 'size' => null, 'fps' => null, 'mime' => $rules['source_mime']]],
            ['duration_ms' => $measured, 'width' => null, 'height' => null, 'mime' => $mime]);
    }

    /**
     * @param  array<string, mixed>  $payload  the body about to be sent
     * @param  array<string, mixed>  $approved  what the approved hash covers: the images in their order with the hash of the bytes sent, the prompt, the model, the task, the frame, the resolution and the length asked for
     * @return ?string what in the body is not what was approved: its parts are not one video by uri, the approved images in their order and one text; an image of other bytes; another prompt, model, task or output; null when the body is the approved request
     */
    public static function payloadProblem(array $payload, array $approved): ?string
    {
        $parts = array_values((array) ($payload['input'] ?? []));
        $images = array_values(array_filter($parts, static fn (mixed $part): bool => is_array($part) && ($part['type'] ?? null) === 'image'));
        $expected = array_values((array) $approved['images']);

        if (array_column($parts, 'type') !== ['video', ...array_fill(0, count($expected), 'image'), 'text'] || ! is_string($parts[0]['uri'] ?? null) || $parts[0]['uri'] === '' || isset($parts[0]['data'])) {
            return 'Body khong gom dung mot video theo uri, '.count($expected).' anh theo thu tu va mot prompt';
        }

        foreach ($expected as $index => $image) {
            if (! hash_equals((string) $image['sent_sha256'], hash('sha256', (string) base64_decode((string) ($images[$index]['data'] ?? ''), true))) || ($images[$index]['mime_type'] ?? null) !== $image['sent_mime']) {
                return 'Image '.($index + 1).' trong body khong phai ban da duyet';
            }
        }

        $format = ['type' => 'video', 'aspect_ratio' => $approved['aspect_ratio'], 'resolution' => $approved['resolution'], 'duration' => $approved['response_duration'], 'delivery' => 'uri'];

        return match (true) {
            ($parts[count($parts) - 1]['text'] ?? null) !== $approved['prompt'] => 'Prompt trong body khong phai prompt da duyet',
            ($payload['model'] ?? null) !== $approved['model'] => 'Model trong body khong phai model da duyet',
            ($payload['generation_config']['video_config']['task'] ?? null) !== $approved['task'] => 'Task trong body khong phai task da duyet',
            ($payload['response_format'] ?? null) !== $format => 'Khung, do phan giai hoac do dai trong body khong phai ban da duyet',
            ($parts[0]['mime_type'] ?? null) !== $approved['source_video']['mime'] => 'Loai file video trong body khong phai ban da duyet',
            default => null,
        };
    }

    private function resume(GeminiOmniVideoClient $client, MediaProbe $probe, string $name): int
    {
        $file = $this->evidenceDir().DIRECTORY_SEPARATOR.basename($name);

        if (! str_starts_with(basename($file), (string) config('video.omni.evidence_prefix'))) {
            $this->error('Khong phai ho so luot thu Omni: '.$file.'.');

            return self::FAILURE;
        }

        $hash = $this->readRecord($file)['request']['request_sha256'] ?? null;
        $lock = is_string($hash) ? $this->lock($hash) : null;

        if ($lock === null) {
            $this->error(is_string($hash)
                ? 'Dang co tien trinh khac xu ly request cua ho so nay — khong lam gi.'
                : 'Khong doc duoc ho so luot thu '.$file.'.');

            return self::FAILURE;
        }

        try {
            $record = $this->readRecord($file);

            if (! is_array($record) || ($record['request']['request_sha256'] ?? null) !== $hash) {
                $this->error('Ho so '.$file.' da doi hoac khong doc duoc sau khi lay khoa — khong lam gi.');

                return self::FAILURE;
            }

            if (! in_array($record['status'] ?? null, self::RESUMABLE, true) || ! is_string($record['submit']['job_id'] ?? null)
                || ! is_string($record['video_path'] ?? null)) {
                $this->error('Ho so o trang thai '.json_encode($record['status'] ?? null).' — chi tiep tuc duoc khi da co ma file va chua tai xong.');

                return self::FAILURE;
            }

            $entry = self::pollEntry($record);

            if ($entry === null) {
                $this->error('Ho so '.$file.' khong ghi phien ban API cua request — khong poll duoc.');

                return self::FAILURE;
            }

            $record['resumed_at'][] = now()->toIso8601String();

            return $this->collect($client, $probe, $entry, $file, $record);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return array{0: ?array<string, mixed>, 1: array{group: string, aspect_ratio: string, resolution: string, duration: ?string, task: ?string, expected: array<string, int>}, 2: ?string} the registry entry of the run, the settings it sends checked against that entry's capability, and why it cannot be sent
     */
    private function settings(VideoModelRegistry $registry): array
    {
        $none = ['group' => '', 'aspect_ratio' => '', 'resolution' => '', 'duration' => null, 'task' => null, 'expected' => []];
        $group = (string) ($this->option('group') ?: self::TASK);
        $model = (string) $this->option('model');

        if (! in_array($group, [SceneClipDispatchService::FILM_TASK, SceneClipDispatchService::TASK], true)) {
            return [null, $none, '--group phai la '.SceneClipDispatchService::FILM_TASK.' hoac '.SceneClipDispatchService::TASK.'.'];
        }

        try {
            $entry = $model === '' ? $registry->defaultFor($group) : $registry->find($group, $model);
        } catch (InvalidArgumentException $e) {
            return [null, $none, 'Registry '.$group.' loi: '.$e->getMessage()];
        }

        if ($entry === null) {
            return [null, $none, 'Model '.$model.' khong co trong nhom '.$group.' cua registry — bo sung capability truoc, khong bo qua registry.'];
        }

        if (($entry['method'] ?? null) !== VideoModelRegistry::INTERACTIONS) {
            return [null, $none, 'Model '.$entry['id'].' khong goi qua interactions — lenh nay chi thu Omni.'];
        }

        $controls = (array) $entry['controls'];
        $aspect = (string) ($this->option('aspect') ?: $controls['default_aspect_ratio']);
        $resolution = (string) ($this->option('resolution') ?: $controls['default_resolution']);

        foreach (['aspect_ratios' => $aspect, 'resolutions' => $resolution] as $key => $value) {
            if (! in_array($value, (array) $controls[$key], true)) {
                return [null, $none, $value.' ngoai '.$key.' cua '.$entry['id'].' trong registry ('.implode(', ', (array) $controls[$key]).').'];
            }
        }

        $given = (string) $this->option('duration');
        $seconds = $given === '' ? ($controls['default_duration'] ?? null) : (ctype_digit($given) ? (int) $given : -1);
        $field = ($controls['duration_control'] ?? null) === 'request_field';

        if ($seconds !== null) {
            $allowed = array_key_exists('durations', $controls) ? in_array($seconds, (array) $controls['durations'], true) : $seconds >= self::MIN_SECONDS && $seconds <= (int) $controls['max_seconds'];

            if (! $field || ! $allowed) {
                return [null, $none, ! $field
                    ? $entry['id'].' khong nhan do dai qua request (duration_control '.($controls['duration_control'] ?? '—').').'
                    : 'Do dai '.$given.' giay ngoai capability cua '.$entry['id'].' ('.(array_key_exists('durations', $controls) ? implode(', ', (array) $controls['durations']) : self::MIN_SECONDS.'–'.$controls['max_seconds']).' giay).'];
            }
        } elseif ($field) {
            return [null, $none, $entry['id'].' nhan do dai qua request — can --duration (khong gui thi API mac dinh 10 giay).'];
        }

        $task = match ((string) $this->option('task')) {
            '' => $controls['task'] ?? null,
            'none' => null,
            default => (string) $this->option('task'),
        };

        if ($task !== null && ! array_key_exists($task, self::TASK_IMAGES)) {
            return [null, $none, in_array($task, VideoModelRegistry::TASKS, true)
                ? 'Task '.$task.' can video nguon ma --task khong cap duoc — noi dai dung --extend-from; sua video chua co trong lenh nay.'
                : '--task phai la none hoac mot trong '.implode(', ', array_keys(self::TASK_IMAGES)).'.'];
        }

        $expected = self::expected($aspect, $resolution, $seconds === null ? null : $seconds * 1000);

        if ($expected === null) {
            return [null, $none, 'Chua co kich thuoc do cho '.$aspect.' '.$resolution.' trong video.omni.output_sizes — them truoc khi gui.'];
        }

        return [$entry, [
            'group' => $group,
            'aspect_ratio' => $aspect,
            'resolution' => $resolution,
            'duration' => $seconds === null ? null : $seconds.'s',
            'task' => $task,
            'expected' => $expected,
        ], null];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{usd: ?float, basis: string} the cost of the clip from the price per second of its resolution in the evidence file of the model; null when that file gives no price for it
     */
    private function estimate(array $entry, string $resolution, int $seconds, bool $extend): array
    {
        $name = (string) ($entry['evidence']['contract'] ?? '');
        $file = $this->evidenceDir().DIRECTORY_SEPARATOR.$name;
        $pricing = is_file($file) ? (array) ((json_decode((string) file_get_contents($file), true) ?? [])['documented']['pricing'] ?? []) : [];
        $rate = $pricing[$resolution.'_usd_per_second'] ?? null;

        if (! is_int($rate) && ! is_float($rate)) {
            return ['usd' => null, 'basis' => 'chua xac dinh — bang chung '.$name.' khong co gia '.$resolution];
        }

        return [
            'usd' => round($rate * $seconds, 3),
            'basis' => $rate.' USD/giay '.$resolution.' x '.$seconds.' giay theo '.$name.($extend ? '; bang gia khong ghi gia rieng cho noi dai, tinh nhu video moi' : ''),
        ];
    }

    /** @return array<string, mixed>|null */
    private function readRecord(string $file): ?array
    {
        $record = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($record) ? $record : null;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $record
     */
    private function collect(GeminiOmniVideoClient $client, MediaProbe $probe, array $entry, string $file, array $record): int
    {
        $jobId = (string) $record['submit']['job_id'];
        $poll = null;
        $polls = (int) ($record['polls'] ?? 0);
        $limit = $polls + (int) $this->option('poll-limit');

        while ($polls < $limit) {
            $polls++;
            $poll = $client->poll($entry, $jobId);
            $record['polls'] = $polls;
            $record['poll'] = $this->plain($poll);
            $this->save($file, $record);

            if (! $poll['ok'] || $poll['done']) {
                break;
            }

            sleep(max(1, (int) $this->option('poll-seconds')));
        }

        if ($poll === null || ! $poll['ok'] || ! $poll['done']) {
            $final = $poll !== null && ! $poll['ok'] && $poll['done'];
            $record['status'] = $final ? self::DOWNLOAD_FAILED : self::POLL_STOPPED;
            $this->save($file, $record);
            $this->error(($final ? 'File loi: ' : 'Chua san sang: ').($record['poll']['error'] ?? 'het luot hoi')
                .' — tiep tuc bang --resume='.basename($file).', khong gui lai.');

            return self::FAILURE;
        }

        $path = (string) $record['video_path'];
        $download = $client->download((string) $poll['video_uri'], $path);
        $record['download'] = array_diff_key($this->plain($download), ['local_path' => true]) + ['path' => $path];

        if (! $download['ok']) {
            $record['status'] = self::DOWNLOAD_FAILED;
            $this->save($file, $record);
            $this->error('Tai that bai: '.$record['download']['error'].' — tai lai bang --resume='.basename($file).'.');

            return self::FAILURE;
        }

        $measured = $probe->inspect((string) $download['local_path']);
        @unlink((string) $download['local_path']);
        $record['probe'] = $measured;

        if (! $measured['ok']) {
            $record['status'] = self::MEASURE_FAILED;
            $this->save($file, $record);
            $this->error('Da tai '.$path.' nhung KHONG do duoc: '.$measured['error'].' — file va ho so duoc giu.');

            return self::FAILURE;
        }

        $sourceMs = $record['request']['extend_from']['video_ms'] ?? null;
        $frozen = is_array($record['request']['expected'] ?? null);
        $record['target'] = self::verdict($measured, $frozen ? array_map('intval', $record['request']['expected']) : self::legacyExpected(), is_int($sourceMs) ? $sourceMs : null, is_string($record['request']['audio_policy'] ?? null) ? $record['request']['audio_policy'] : null)
            + ['expected_basis' => $frozen ? 'frozen_with_request' : 'config_for_a_record_that_froze_none'];
        $record['status'] = self::MEASURED;

        if (! $this->write($file, $record)) {
            $this->error('Do xong nhung khong ghi duoc ho so '.$file.'.');

            return self::FAILURE;
        }

        $this->info(sprintf('Do duoc: hinh %s ms, tieng %s ms, container %d ms, %dx%d, %d luong hinh, %d luong tieng. File: %s',
            $record['target']['video_ms'] ?? '?', $record['target']['audio_ms'] ?? '?', $measured['duration_ms'],
            $measured['width'], $measured['height'], $measured['video_count'], $measured['audio_count'], $path));
        $record['target']['met']
            ? $this->info('DAT muc tieu do dai, kich thuoc va dong bo hinh-tieng. Noi dung tieng (co nhac/thoai khong) phai nghe duyet.')
            : $this->warn('KHONG DAT muc tieu: '.implode('; ', $record['target']['failures']).' — van la ket qua thuc nghiem hop le.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $record  a probe record
     * @return ?array{api_version: string} what polling the file of the record needs, read from the record itself so a later registry never decides it; null when the record names no API version
     */
    public static function pollEntry(array $record): ?array
    {
        $version = $record['request']['api_version'] ?? null;

        if (! is_string($version) && preg_match('#/(v1beta|v1)/#', (string) ($record['request']['endpoint'] ?? ''), $match) === 1) {
            $version = $match[1];
        }

        return is_string($version) && in_array($version, ['v1', 'v1beta'], true) ? ['api_version' => $version] : null;
    }

    /**
     * @return ?array{duration_ms: int, duration_tolerance_ms: int, width: int, height: int, video_streams: int, audio_streams: int, av_drift_tolerance_ms: int, extension_min_ms: int, extension_max_ms: int} what the file of a request with this frame, resolution and length must measure, frozen with the request so a later config never judges it; the length of the config target when the request names none; null when config gives no frame size for the setting
     */
    public static function expected(string $aspect, string $resolution, ?int $durationMs): ?array
    {
        $size = ((array) config('video.omni.output_sizes'))[$aspect][$resolution] ?? null;

        if (! is_array($size) || count($size) !== 2) {
            return null;
        }

        [$width, $height] = array_map('intval', array_values($size));

        return ['duration_ms' => $durationMs ?? (int) config('video.omni.target.duration_ms'), 'width' => $width, 'height' => $height] + self::legacyExpected();
    }

    /** @return array<string, int> the config target, which judged every record made before a request froze its own */
    private static function legacyExpected(): array
    {
        return array_map('intval', (array) config('video.omni.target'));
    }

    /**
     * @param  array<string, mixed>  $measured
     * @param  array<string, int>  $target  the expected values the request froze
     * @param  ?string  $audioPolicy  the audio policy the request pinned (request.audio_policy of a run of a shot); allow_silent takes a file without an audio stream as it takes one with a stream in step with the picture, while require_audio and a request that pinned none keep the count of the target
     * @return array{met: bool, failures: list<string>, video_ms: ?int, audio_ms: ?int, video_start_ms: ?int, audio_start_ms: ?int,
     *               duration_basis: string, expected: array<string, int>, audio_content: string}
     */
    public static function verdict(array $measured, array $target, ?int $sourceMs = null, ?string $audioPolicy = null): array
    {
        $silent = $audioPolicy === MotoContract::AUDIO_ALLOW_SILENT && (int) $measured['audio_count'] === 0;
        $failures = [];
        $videoMs = self::streamMs($measured['video'] ?? null);
        $audioMs = self::streamMs($measured['audio'] ?? null);
        $tolerance = (int) $target['duration_tolerance_ms'];
        $basis = $sourceMs === null ? 'single_clip' : 'extension_unmatched';

        if ((int) $measured['video_count'] !== (int) $target['video_streams']) {
            $failures[] = sprintf('%d luong hinh, muc tieu %d', $measured['video_count'], $target['video_streams']);
        }

        if ($videoMs === null) {
            $failures[] = 'khong doc duoc thoi luong cua luong hinh';
        } elseif ($sourceMs !== null) {
            [$min, $max] = [(int) $target['extension_min_ms'], (int) $target['extension_max_ms']];
            $basis = match (true) {
                $videoMs >= $min - $tolerance && $videoMs <= $max + $tolerance => 'continuation_only',
                $videoMs >= $sourceMs + $min - $tolerance && $videoMs <= $sourceMs + $max + $tolerance => 'includes_source',
                default => 'extension_unmatched',
            };

            if ($basis === 'extension_unmatched') {
                $failures[] = sprintf('luong hinh %d ms khong khop phan noi them %d–%d ms, du tinh rieng hay cong nguon %d ms', $videoMs, $min, $max, $sourceMs);
            }
        } elseif (abs($videoMs - (int) $target['duration_ms']) > $tolerance) {
            $failures[] = sprintf('luong hinh %d ms, muc tieu %d ± %d ms', $videoMs, $target['duration_ms'], $tolerance);
        }

        $width = $measured['video']['width'] ?? $measured['width'];
        $height = $measured['video']['height'] ?? $measured['height'];

        if ((int) $width !== (int) $target['width'] || (int) $height !== (int) $target['height']) {
            $failures[] = sprintf('kich thuoc %dx%d, muc tieu %dx%d', $width, $height, $target['width'], $target['height']);
        }

        $videoStart = self::startMs($measured['video'] ?? null);
        $audioStart = self::startMs($measured['audio'] ?? null);
        $drift = (int) $target['av_drift_tolerance_ms'];

        if (! $silent && (int) $measured['audio_count'] !== (int) $target['audio_streams']) {
            $failures[] = sprintf('%d luong tieng, muc tieu %d', $measured['audio_count'], $target['audio_streams']);
        } elseif (! $silent && ($audioMs === null || $videoMs === null || $videoStart === null || $audioStart === null)) {
            $failures[] = 'chua xac minh dong bo: thieu thoi diem bat dau hoac thoi luong cua luong hinh hay tieng';
        } elseif (! $silent) {
            if (abs($audioStart - $videoStart) > $drift) {
                $failures[] = sprintf('tieng bat dau o %d ms, hinh o %d ms, lech qua %d ms', $audioStart, $videoStart, $drift);
            }

            if (abs(($audioStart + $audioMs) - ($videoStart + $videoMs)) > $drift) {
                $failures[] = sprintf('tieng ket thuc o %d ms, hinh o %d ms, lech qua %d ms', $audioStart + $audioMs, $videoStart + $videoMs, $drift);
            }
        }

        return [
            'met' => $failures === [],
            'failures' => $failures,
            'video_ms' => $videoMs,
            'audio_ms' => $audioMs,
            'duration_basis' => $basis,
            'video_start_ms' => $videoStart,
            'audio_start_ms' => $audioStart,
            'expected' => array_map('intval', $target),
            'audio_content' => $silent
                ? 'none: the file has no audio stream, which the audio policy allow_silent of the request takes'
                : 'unverified: one audio stream proves sound exists, not that it holds no music or speech — listen before approval',
        ] + ($audioPolicy === null ? [] : ['audio_policy' => $audioPolicy]);
    }

    private static function streamMs(mixed $stream): ?int
    {
        return self::milliseconds(is_array($stream) ? ($stream['duration'] ?? null) : null);
    }

    private static function startMs(mixed $stream): ?int
    {
        return self::milliseconds(is_array($stream) ? ($stream['start_time'] ?? null) : null);
    }

    private static function milliseconds(mixed $seconds): ?int
    {
        return is_int($seconds) || is_float($seconds) ? (int) round($seconds * 1000) : null;
    }

    private function earlierRun(string $requestHash): ?string
    {
        foreach (glob($this->evidenceDir().DIRECTORY_SEPARATOR.config('video.omni.evidence_prefix').'*.json') ?: [] as $file) {
            $record = json_decode((string) @file_get_contents($file), true);

            if (! is_array($record) || ! is_string($record['request']['request_sha256'] ?? null)) {
                return 'Ho so '.basename($file).' khong doc duoc — doi soat tay truoc khi gui, vi no co the la mot luot da tinh phi. Chua gui gi.';
            }

            if ($record['request']['request_sha256'] !== $requestHash) {
                continue;
            }

            $status = (string) ($record['status'] ?? '');

            if ($status === self::SUBMIT_FAILED) {
                continue;
            }

            if (in_array($status, [self::MEASURED, self::MEASURE_FAILED], true) && $this->option('repeat')) {
                continue;
            }

            return match (true) {
                in_array($status, self::RESUMABLE, true) => 'Request nay da gui ('.basename($file).', '.$status.') — dung --resume='.basename($file).', khong gui lai.',
                in_array($status, [self::SUBMITTING, self::AMBIGUOUS], true) => 'Request nay co ket qua CHUA RO ('.basename($file).') — kiem tra tay, khong gui lai.',
                default => 'Request nay da do xong ('.basename($file).'). Gui lai la tra tien them: them --repeat neu that su muon.',
            };
        }

        return null;
    }

    /** @param array<string, mixed> $record */
    private function save(string $file, array $record): void
    {
        if (! $this->write($file, $record)) {
            $this->error('Khong ghi duoc ho so '.$file.': trang thai '.json_encode($record['status'] ?? null)
                .', ma file '.json_encode($record['submit']['job_id'] ?? null).' — giu dong nay.');
        }
    }

    /** @param array<string, mixed> $record */
    private function write(string $file, array $record): bool
    {
        $temp = $file.'.tmp';

        try {
            $json = json_encode($record, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $json);

            if (@file_put_contents($temp, $json, LOCK_EX) !== strlen($json)
                || ! hash_equals($hash, (string) @hash_file('sha256', $temp))
                || ! @rename($temp, $file)) {
                @unlink($temp);

                return false;
            }

            clearstatcache(true, $file);

            return hash_equals($hash, (string) @hash_file('sha256', $file));
        } catch (\Throwable) {
            @unlink($temp);

            return false;
        }
    }

    /** @return resource|null */
    private function lock(string $requestHash)
    {
        $handle = @fopen($this->evidenceDir().DIRECTORY_SEPARATOR.config('video.omni.evidence_prefix').'lock_'.$requestHash.'.lock', 'c');

        if ($handle === false) {
            return null;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function recordPath(): string
    {
        return $this->evidenceDir().DIRECTORY_SEPARATOR.config('video.omni.evidence_prefix').now()->format('Y_m_d_His').'_'.Str::lower(Str::random(6)).'.json';
    }

    private function evidenceDir(): string
    {
        return rtrim((string) config('video.provider_evidence_dir'), '/\\');
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $entry
     * @return array{0: list<array<string, mixed>>, 1: ?string}
     */
    private function images(string $projectId, array $ids, array $entry, bool $allowNone = false): array
    {
        $ids = array_values(array_filter(array_map('trim', $ids), static fn (string $id): bool => $id !== ''));

        if ($ids === [] && $allowNone) {
            return [[], null];
        }

        if ($projectId === '' || $ids === []) {
            return [[], 'Can --project va it nhat mot --artifact.'];
        }

        if (count($ids) > (int) $entry['controls']['max_reference_images'] || count($ids) !== count(array_unique($ids))) {
            return [[], 'Toi da '.$entry['controls']['max_reference_images'].' anh, khong lap lai.'];
        }

        $images = [];

        foreach ($ids as $order => $id) {
            $artifact = VideoArtifact::query()->whereKey($id)->where('project_id', $projectId)->first();
            $image = $artifact?->design_image_id === null ? null : VideoDesignImage::query()
                ->whereKey($artifact->design_image_id)->where('project_id', $projectId)->first();

            if ($artifact === null || $image === null) {
                return [[], "Artifact {$id} khong thuoc du an {$projectId} hoac khong gan voi anh thiet ke nao."];
            }

            $status = $image->status instanceof DesignImageStatus ? $image->status->value : (string) $image->status;
            $background = $this->chosenBackground($projectId, $artifact, $image);

            if (($status !== DesignImageStatus::APPROVED->value || (string) $image->selected_artifact_id !== (string) $artifact->id) && $background === null) {
                return [[], "Artifact {$id} khong phai anh DA DUYET dang duoc chon cua {$image->image_code}, cung khong phai anh nen dang chon o Phase 5."];
            }

            [$sent, $problem] = $this->sentImage($artifact, $order, ['kind' => 'artifact', 'artifact_id' => (string) $artifact->id, 'image_code' => (string) $image->image_code, 'image_type' => (string) $image->image_type, 'chosen_background' => $background]);

            if ($problem !== null) {
                return [[], $problem];
            }

            $images[] = $sent;
        }

        return [$images, null];
    }

    /**
     * @param  array<string, mixed>  $described  what the run says of the image, written between its order and its files
     * @return array{0: ?array<string, mixed>, 1: ?string} the image as it is sent — its file read and hashed against the hash recorded, and the copy the API is sent (GeminiOmniVideoClient::reference()) with its hash, size and bytes — or why it cannot be sent
     */
    private function sentImage(VideoArtifact $artifact, int $order, array $described): array
    {
        $id = (string) $artifact->id;
        $mime = (string) $artifact->mime_type;
        $disk = Storage::disk((string) $artifact->storage_disk);
        $bytes = $disk->exists((string) $artifact->storage_path) ? (string) $disk->get((string) $artifact->storage_path) : '';

        if (! in_array($mime, self::IMAGE_MIMES, true) || $bytes === '' || strlen($bytes) > (int) config('video.omni.max_reference_bytes')) {
            return [null, "Artifact {$id}: mime {$mime} hoac kich thuoc ".strlen($bytes).' byte ngoai gioi han.'];
        }

        if (! hash_equals((string) $artifact->sha256, hash('sha256', $bytes))) {
            return [null, "Artifact {$id}: file tren dia khong khop sha256 da ghi."];
        }

        $sent = GeminiOmniVideoClient::reference($bytes, $mime, (array) config('video.omni.reference'));

        if (! $sent['ok']) {
            return [null, "Artifact {$id}: khong tao duoc ban gui API — {$sent['error']}."];
        }

        return [['order' => $order] + $described + [
            'original' => [
                'sha256' => (string) $artifact->sha256,
                'mime' => $mime,
                'bytes' => strlen($bytes),
                'width' => $artifact->width,
                'height' => $artifact->height,
            ],
            'sent' => [
                'sha256' => $sent['sent_sha256'],
                'mime' => $sent['mime'],
                'bytes' => $sent['sent_bytes'],
                'width' => $sent['sent_width'],
                'height' => $sent['sent_height'],
            ],
            'transform' => $sent['transform'],
            'mime' => (string) $sent['mime'],
            'base64' => (string) $sent['base64'],
        ], null];
    }

    /** @return ?string the background whose image a person chose in Phase 5 is this very artifact, as the keyframes read it; null when it is none */
    private function chosenBackground(string $projectId, VideoArtifact $artifact, VideoDesignImage $image): ?string
    {
        foreach (app(LocationSourceService::class)->handedImages($projectId) as $background => $chosen) {
            if ((string) ($chosen['artifact_id'] ?? '') === (string) $artifact->id && (string) ($chosen['image_id'] ?? '') === (string) $image->id
                && (string) ($chosen['sha256'] ?? '') === (string) $artifact->sha256) {
                return (string) $background;
            }
        }

        return null;
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    private function sourceRun(string $name, bool $needsStore): array
    {
        $file = $this->evidenceDir().DIRECTORY_SEPARATOR.basename($name);
        $record = str_starts_with(basename($file), (string) config('video.omni.evidence_prefix')) ? $this->readRecord($file) : null;

        if ($record === null) {
            return [null, 'khong doc duoc ho so nguon '.$file.'.'];
        }

        if (($record['status'] ?? null) !== self::MEASURED || ($record['download']['ok'] ?? false) !== true) {
            return [null, 'ho so nguon chua do xong (trang thai '.json_encode($record['status'] ?? null).').'];
        }

        if ($needsStore && (($record['request']['store'] ?? false) !== true || ! is_string($record['interaction_id'] ?? null))) {
            return [null, 'ho so nguon gui truoc khi luu interaction (store) hoac khong co interaction id — khong Extend multi-turn duoc.'];
        }

        $disk = Storage::disk((string) config('video.veo.disk'));
        $path = (string) ($record['video_path'] ?? '');
        $sha = (string) ($record['download']['sha256'] ?? '');

        if ($path === '' || ! $disk->exists($path) || ! hash_equals($sha, hash('sha256', (string) $disk->get($path)))) {
            return [null, 'video nguon '.$path.' khong con hoac khong khop sha256 da ghi.'];
        }

        return [[
            'record' => basename($file),
            'interaction_id' => $record['interaction_id'] ?? null,
            'video_path' => $path,
            'video_sha256' => $sha,
            'video_ms' => $record['target']['video_ms'] ?? null,
        ], null];
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array{0: ?array<string, mixed>, 1: ?string}
     */
    private function frame(FfmpegRunner $ffmpeg, array $source, int $order): array
    {
        $out = sys_get_temp_dir().DIRECTORY_SEPARATOR.'omni_frame_'.Str::lower(Str::random(8)).'.png';
        $result = $ffmpeg->run(['-v', 'error', '-sseof', '-0.1', '-i', Storage::disk((string) config('video.veo.disk'))->path($source['video_path']),
            '-frames:v', '1', '-y', $out]);
        $bytes = is_file($out) ? (string) file_get_contents($out) : '';
        @unlink($out);

        if (! $result->successful || $bytes === '') {
            return [null, 'khong cat duoc khung cuoi cua '.$source['video_path'].': '.$result->tail(200)];
        }

        $size = @getimagesizefromstring($bytes);
        $sent = GeminiOmniVideoClient::reference($bytes, 'image/png', (array) config('video.omni.reference'));

        if (! $sent['ok']) {
            return [null, 'khung cuoi khong dung duoc lam tham chieu: '.$sent['error']];
        }

        return [[
            'order' => $order,
            'kind' => 'render_frame',
            'source_record' => $source['record'],
            'source_video_sha256' => $source['video_sha256'],
            'frame' => 'end-0.1s',
            'original' => [
                'sha256' => hash('sha256', $bytes),
                'mime' => 'image/png',
                'bytes' => strlen($bytes),
                'width' => is_array($size) ? $size[0] : null,
                'height' => is_array($size) ? $size[1] : null,
            ],
            'sent' => [
                'sha256' => $sent['sent_sha256'],
                'mime' => $sent['mime'],
                'bytes' => $sent['sent_bytes'],
                'width' => $sent['sent_width'],
                'height' => $sent['sent_height'],
            ],
            'transform' => $sent['transform'],
            'mime' => (string) $sent['mime'],
            'base64' => (string) $sent['base64'],
        ], null];
    }

    /** @param list<array<string, mixed>> $images */
    private function saveSent(array $images): bool
    {
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

        foreach ($images as $image) {
            $bytes = (string) base64_decode($image['base64'], true);
            $path = trim((string) config('video.omni.canary_path'), '/').'/sent/'.$image['sent']['sha256'].'.'
                .($extensions[$image['sent']['mime']] ?? 'bin');

            try {
                $disk = Storage::disk((string) config('video.veo.disk'));
                $written = $disk->put($path, $bytes) === true
                    && hash_equals((string) $image['sent']['sha256'], hash('sha256', (string) $disk->get($path)));
            } catch (\Throwable) {
                $written = false;
            }

            if (! $written) {
                $this->error('Khong luu duoc ban gui API '.$path.' de duyet — chua gui gi.');

                return false;
            }

            $this->line('Ban gui API: '.$disk->path($path));
        }

        return true;
    }

    /**
     * @param  array<mixed>  $result  an answer of the provider client: of the submit, a poll or the download
     * @return array<mixed> what the record keeps of it, at every depth: its enums as their values, no temporary address of a file (TEMPORARY_URIS), and every string cleaned of the addresses and credentials it quotes (clean()) — the ids of the task and of the file, the codes, the hashes, the measures and the words of an error stay, and a resumed run asks the provider for the address again
     */
    public static function plain(array $result): array
    {
        $kept = [];

        foreach ($result as $key => $value) {
            if (in_array($key, self::TEMPORARY_URIS, true) && is_string($value)) {
                continue;
            }

            $kept[$key] = match (true) {
                is_array($value) => self::plain($value),
                is_string($value) => self::clean($value),
                $value instanceof \BackedEnum => $value->value,
                default => $value,
            };
        }

        return $kept;
    }

    /**
     * @param  string  $text  a string of an answer of the provider, such as its error message
     * @return string the same string with no temporary address and no credential (SECRETS); the rest of it unchanged
     */
    public static function clean(string $text): string
    {
        return (string) preg_replace(array_keys(self::SECRETS), array_values(self::SECRETS), $text);
    }
}
