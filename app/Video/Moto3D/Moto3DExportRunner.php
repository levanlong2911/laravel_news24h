<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use App\Video\Media\FfmpegBinary;
use App\Video\Media\Mp4Probe;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs the processes of a 3D export on this machine and nothing else: the Node executor scripts/moto3d/export.mjs (headless
 * Chrome over the DevTools Protocol, frames or model views written into one directory) and FFmpeg (frames to MP4). It reads the
 * progress lines of the executor (protocol moto3d-export-progress-v1) and hands every event to its caller, who may stop the run;
 * a stopped run kills only the process tree it started. It knows no database row.
 * Three modes: "shot" (the frames of one plan), "sequence" (the frames of the whole timeline) and "model" (views and GLB).
 * When the capture page gives a check report (a shot with an execution, or a sequence), the executor writes it as
 * report.json beside the frames, with a copy of every key frame it names as keyframe_%06d.png; report() reads it back.
 */
class Moto3DExportRunner
{
    /** @var string the progress protocol of the executor, scripts/moto3d/export-lib.mjs PROTOCOL */
    public const PROTOCOL = 'moto3d-export-progress-v1';

    /** @var string the check report the executor writes beside the frames, scripts/moto3d/export-lib.mjs REPORT_FILE */
    public const REPORT_FILE = 'report.json';

    /** @var list<string> the formats of a report: one shot, the whole timeline (export-lib.mjs REPORT_FORMATS) */
    public const REPORT_FORMATS = ['moto-3d-shot-report-v1', 'moto-3d-sequence-report-v1'];

    /** @var string the file of a key frame of a report, sprintf pattern of the frame index */
    public const KEYFRAME_FILE = 'keyframe_%06d.png';

    /** @var list<string> the values of --verify-seek (export-lib.mjs): keyframes re-renders the key frames of the report and 25 frames spread over the shot, true every frame, each in reverse and in a shuffled order, and compares them byte for byte with the sequential export */
    public const VERIFY_SEEK_MODES = ['keyframes', 'true'];

    /** @var string the result the executor writes beside the frames once every re-rendered frame matched (export.mjs verifyFrames) */
    public const SEEK_CHECK_FILE = 'seek-check.json';

    /** @var string the error code of the executor when a re-rendered frame differs from the sequential export */
    public const SEEK_MISMATCH = 'seek_mismatch';

    /** @var string the executor, relative to the project root */
    public const SCRIPT = 'scripts/moto3d/export.mjs';

    /** @var int the smallest Node major version with a global WebSocket */
    public const NODE_MAJOR = 22;

    /** @var int how often the caller is asked whether to go on, in microseconds */
    private const TICK_US = 200000;

    private ?string $problem = null;

    private bool $checked = false;

    public function __construct(
        private readonly FfmpegBinary $ffmpeg,
        private readonly Mp4Probe $probe,
    ) {}

    /**
     * @return ?string why this machine cannot export now, in Vietnamese: Chrome, Node 22+, the executor, ffmpeg or ffprobe missing; null when it can
     */
    public function problem(): ?string
    {
        if ($this->checked) {
            return $this->problem;
        }

        $this->checked = true;
        $chrome = (string) config('video.moto3d.chrome_bin');
        $node = (string) config('video.moto3d.node_bin');
        $missing = [];

        if (! self::executableExists($chrome)) {
            $missing[] = 'không tìm thấy Chrome/Chromium "'.$chrome.'" (đặt VIDEO_3D_CHROME_BIN)';
        }

        $major = $this->nodeMajor($node);

        if ($major === null) {
            $missing[] = 'không chạy được Node "'.$node.'" (đặt VIDEO_3D_NODE_BIN)';
        } elseif ($major < self::NODE_MAJOR) {
            $missing[] = 'Node '.$major.' quá cũ, cần Node '.self::NODE_MAJOR.' trở lên (WebSocket toàn cục)';
        }

        if (! is_file(base_path(self::SCRIPT))) {
            $missing[] = 'thiếu bộ xuất '.self::SCRIPT;
        }

        if (($ffmpeg = $this->ffmpeg->problem()) !== null) {
            $missing[] = 'ffmpeg: '.$ffmpeg;
        }

        if (($ffprobe = $this->probe->problem()) !== null) {
            $missing[] = 'ffprobe: '.$ffprobe;
        }

        return $this->problem = $missing === [] ? null : implode('; ', $missing);
    }

    /**
     * Runs the executor until it ends or the caller stops it.
     *
     * @param  array{url: string, out: string, mode: string, width: int, height: int, frames?: int, state_at_ms?: int, views?: list<string>, total_seconds?: int}  $job  mode shot, sequence or model; total_seconds replaces the configured total time of the run (a whole timeline is longer than one shot)
     * @param  callable(array<string, mixed>): bool  $onEvent  every progress event; false stops the run
     * @param  callable(): bool  $onTick  asked about every 200 ms; false stops the run
     * @return array{ok: bool, code: ?string, message: ?string, stopped: bool, exit_code: ?int, log: list<string>} ok when the executor said done and exited 0; stopped when the caller stopped it; else the code and message of its error event, or of its exit
     */
    public function capture(array $job, callable $onEvent, callable $onTick): array
    {
        $process = new Process(array_merge([(string) config('video.moto3d.node_bin'), base_path(self::SCRIPT)], self::nodeArguments($job)), base_path());
        $process->setTimeout(null);
        $input = new InputStream;
        $process->setInput($input);
        $buffer = '';
        $done = false;
        $error = null;
        $log = [];
        $stopped = false;

        try {
            $process->start();
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => 'executor_start_failed', 'message' => $e->getMessage(), 'stopped' => false, 'exit_code' => null, 'log' => []];
        }

        $read = function (bool $final) use ($process, &$buffer, &$done, &$error, &$log, $onEvent): bool {
            $buffer .= $process->getIncrementalOutput();
            $lines = explode("\n", $buffer);
            $buffer = $final ? '' : (string) array_pop($lines);

            foreach ($lines as $line) {
                $event = self::parseLine($line);

                if ($event === null) {
                    continue;
                }

                match ($event['event']) {
                    'done' => $done = true,
                    'error' => $error = $event,
                    'log' => $log = array_slice([...$log, (string) ($event['text'] ?? '')], -5),
                    default => null,
                };

                if (! $onEvent($event)) {
                    return false;
                }
            }

            return true;
        };

        while ($process->isRunning()) {
            if (! $read(false) || ! $onTick()) {
                $stopped = true;
                $process->stop(10);

                break;
            }

            usleep(self::TICK_US);
        }

        $input->close();

        if (! $stopped) {
            $read(true);
        }

        $exit = $process->getExitCode();

        if ($stopped) {
            return ['ok' => false, 'code' => 'stopped', 'message' => 'dừng theo yêu cầu', 'stopped' => true, 'exit_code' => $exit, 'log' => $log];
        }

        if ($done && $exit === 0) {
            return ['ok' => true, 'code' => null, 'message' => null, 'stopped' => false, 'exit_code' => 0, 'log' => $log];
        }

        $stderr = trim($process->getErrorOutput());

        return [
            'ok' => false,
            'code' => (string) ($error['code'] ?? 'executor_exit'),
            'message' => (string) ($error['message'] ?? ('bộ xuất thoát mã '.var_export($exit, true).($stderr === '' ? '' : ': '.mb_substr($stderr, -400)))),
            'stopped' => false,
            'exit_code' => $exit,
            'log' => $log,
        ];
    }

    /**
     * Encodes the frames frame_%06d.png of $dir into one H.264 MP4 at $target.
     *
     * @param  array<string, mixed>  $preset  the pinned preset: width, height, fps, encoder, encoder_preset, profile, crf, pix_fmt, colorspace, range
     * @param  callable(): bool  $onTick  asked about every 200 ms; false stops FFmpeg
     * @return array{ok: bool, code: ?string, message: ?string, stopped: bool}
     */
    public function encode(string $dir, int $frames, array $preset, string $target, int $timeoutSeconds, callable $onTick): array
    {
        $process = new Process(array_merge([$this->ffmpeg->path()], self::encodeArguments($dir, $frames, $preset, $target)), $dir);
        $process->setTimeout(null);
        $started = microtime(true);

        try {
            $process->start();
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => 'encode_failed', 'message' => 'không chạy được ffmpeg: '.$e->getMessage(), 'stopped' => false];
        }

        while ($process->isRunning()) {
            if (! $onTick()) {
                $process->stop(5);

                return ['ok' => false, 'code' => 'stopped', 'message' => 'dừng theo yêu cầu', 'stopped' => true];
            }

            if (microtime(true) - $started > $timeoutSeconds) {
                $process->stop(5);

                return ['ok' => false, 'code' => 'encode_timeout', 'message' => 'ffmpeg chạy quá '.$timeoutSeconds.' giây', 'stopped' => false];
            }

            usleep(self::TICK_US);
        }

        if (! $process->isSuccessful() || ! is_file($target) || (int) filesize($target) === 0) {
            $stderr = trim($process->getErrorOutput());

            return ['ok' => false, 'code' => 'encode_failed', 'message' => 'ffmpeg thoát mã '.var_export($process->getExitCode(), true).($stderr === '' ? '' : ': '.mb_substr($stderr, -400)), 'stopped' => false];
        }

        return ['ok' => true, 'code' => null, 'message' => null, 'stopped' => false];
    }

    /**
     * @param  array{url: string, out: string, mode: string, width: int, height: int, frames?: int, state_at_ms?: int, views?: list<string>, total_seconds?: int, verify_seek?: ?string}  $job  verify_seek is the seek check the request pinned (VERIFY_SEEK_MODES), null or absent for none
     * @return list<string> the arguments of the executor for that job, every option in the --name=value form, with the configured timeouts and Chrome flags
     */
    public static function nodeArguments(array $job): array
    {
        $timeouts = (array) config('video.moto3d.timeouts');
        $total = isset($job['total_seconds']) ? (int) $job['total_seconds'] : (int) ($job['mode'] === 'model' ? ($timeouts['model_seconds'] ?? 300) : ($timeouts['total_seconds'] ?? 2400));
        $arguments = [
            '--mode='.$job['mode'],
            '--url='.$job['url'],
            '--out='.$job['out'],
            '--chrome='.(string) config('video.moto3d.chrome_bin'),
            '--width='.(int) $job['width'],
            '--height='.(int) $job['height'],
            '--load-timeout='.((int) ($timeouts['load_seconds'] ?? 120) * 1000),
            '--frame-timeout='.((int) ($timeouts['frame_seconds'] ?? 60) * 1000),
            '--total-timeout='.($total * 1000),
            '--watch-stdin',
        ];

        if ($job['mode'] === 'shot' || $job['mode'] === 'sequence') {
            $arguments[] = '--frames='.(int) $job['frames'];

            if ($job['mode'] === 'shot' && isset($job['state_at_ms'])) {
                $arguments[] = '--state-at='.(int) $job['state_at_ms'];
            }

            if (in_array($job['verify_seek'] ?? null, self::VERIFY_SEEK_MODES, true)) {
                $arguments[] = '--verify-seek='.$job['verify_seek'];
            }
        } else {
            $views = (array) ($job['views'] ?? config('video.moto3d.standard_views'));
            $arguments[] = '--views='.implode(',', array_map(static fn (string $name, string $capture): string => $name === $capture ? $name : $name.'='.$capture, array_keys($views), $views));
        }

        foreach ((array) config('video.moto3d.chrome_flags') as $flag) {
            $arguments[] = '--chrome-flag='.$flag;
        }

        return $arguments;
    }

    /**
     * @param  array<string, mixed>  $preset
     * @return list<string> the FFmpeg arguments (no binary) that read exactly $frames frames frame_%06d.png from 0 at the preset rate and write H.264 yuv420p BT.709 with no audio and faststart
     */
    public static function encodeArguments(string $dir, int $frames, array $preset, string $target): array
    {
        $colorspace = (string) $preset['colorspace'];

        return [
            '-v', 'error', '-nostdin', '-y',
            '-f', 'image2', '-framerate', (string) (int) $preset['fps'], '-start_number', '0',
            '-i', rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'frame_%06d.png',
            '-frames:v', (string) $frames,
            '-vf', 'scale=w='.(int) $preset['width'].':h='.(int) $preset['height'].':flags=lanczos+accurate_rnd+full_chroma_int:out_color_matrix='.$colorspace.':out_range='.(string) $preset['range'].',setsar=1,format='.(string) $preset['pix_fmt'],
            '-c:v', (string) $preset['encoder'], '-preset', (string) $preset['encoder_preset'], '-crf', (string) (int) $preset['crf'], '-profile:v', (string) $preset['profile'],
            '-pix_fmt', (string) $preset['pix_fmt'], '-colorspace', $colorspace, '-color_primaries', $colorspace, '-color_trc', $colorspace, '-color_range', (string) $preset['range'],
            '-an', '-movflags', '+faststart', $target,
        ];
    }

    /**
     * @param  string  $dir  the folder of the run
     * @param  ?string  $mode  the seek check the request pinned (VERIFY_SEEK_MODES), null for none
     * @param  array{ok: bool, code?: ?string, message?: ?string}  $result  what capture() gave
     * @param  int  $frames  the frames the request pinned for the run
     * @return array{status: string, mode: ?string, scope?: string, frames?: int, reverse?: int, shuffled?: int, message?: string} passed only when seek-check.json is the result of the pinned check of this run: the scope of the pinned mode, the pinned number of frames, the same samples in reverse and in shuffled order, every one identical, and at least the samples that mode re-renders (every frame for true; the 25 spread samples, frame 0 and the last frame for keyframes); failed when a frame differed (seek_mismatch) or the run finished without such a result; not_checked when the request pinned no check or the run stopped before it
     */
    public static function seekCheck(string $dir, ?string $mode, array $result, int $frames): array
    {
        if (! in_array($mode, self::VERIFY_SEEK_MODES, true)) {
            return ['status' => 'not_checked', 'mode' => null];
        }

        if (! $result['ok']) {
            $mismatch = ($result['code'] ?? null) === self::SEEK_MISMATCH;

            return $mismatch
                ? ['status' => 'failed', 'mode' => $mode, 'message' => (string) ($result['message'] ?? '')]
                : ['status' => 'not_checked', 'mode' => $mode];
        }

        $file = $dir.DIRECTORY_SEPARATOR.self::SEEK_CHECK_FILE;
        $verification = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $problem = self::seekCheckProblem(is_array($verification) ? $verification : null, $mode, $frames);

        if ($problem !== null) {
            return ['status' => 'failed', 'mode' => $mode, 'message' => self::SEEK_CHECK_FILE.' '.$problem];
        }

        return [
            'status' => 'passed',
            'mode' => $mode,
            'scope' => (string) $verification['scope'],
            'frames' => (int) $verification['total_frames'],
            'reverse' => (int) $verification['reverse']['frames'],
            'shuffled' => (int) $verification['shuffled']['frames'],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $verification  seek-check.json as written by export.mjs verifyFrames()
     * @return ?string why it is not the whole result of the pinned check of a run of $frames frames, null when it is
     */
    private static function seekCheckProblem(?array $verification, string $mode, int $frames): ?string
    {
        if ($verification === null) {
            return 'thiếu hoặc không đọc được.';
        }

        $expectedScope = $mode === 'true' ? 'all_frames' : 'keyframes_and_uniform_samples';
        $reverse = is_array($verification['reverse'] ?? null) ? $verification['reverse'] : null;
        $shuffled = is_array($verification['shuffled'] ?? null) ? $verification['shuffled'] : null;

        if (($verification['scope'] ?? null) !== $expectedScope) {
            return 'kiểm theo phạm vi '.json_encode($verification['scope'] ?? null).', lượt này ghim '.$expectedScope.'.';
        }

        if ((int) ($verification['total_frames'] ?? -1) !== $frames) {
            return 'ghi '.json_encode($verification['total_frames'] ?? null).' khung, lượt xuất ghim '.$frames.' khung.';
        }

        if ($reverse === null || $shuffled === null) {
            return 'thiếu một trong hai lượt tua (ngược, xáo trộn).';
        }

        $reverseSamples = (int) ($reverse['frames'] ?? 0);
        $shuffledSamples = (int) ($shuffled['frames'] ?? 0);

        if ($reverseSamples !== $shuffledSamples) {
            return 'hai lượt tua kiểm số khung khác nhau ('.$reverseSamples.' và '.$shuffledSamples.').';
        }

        if ($reverseSamples !== (int) ($reverse['identical'] ?? -1) || $shuffledSamples !== (int) ($shuffled['identical'] ?? -1)) {
            return 'có khung tua lại không trùng lượt xuất tuần tự.';
        }

        $required = $mode === 'true' ? $frames : self::spreadSampleCount($frames);

        if ($reverseSamples < $required || $reverseSamples > $frames) {
            return 'kiểm '.$reverseSamples.' khung mỗi lượt, chế độ '.$mode.' cần ít nhất '.$required.' và không quá '.$frames.'.';
        }

        return null;
    }

    /**
     * @return int how many distinct frames the keyframes mode re-renders at least: frame 0, the last frame and the 25 frames spread over the shot (export.mjs verifyFrames), before the key frames of the report are added
     */
    private static function spreadSampleCount(int $frames): int
    {
        if ($frames < 1) {
            return 0;
        }

        $samples = [0, $frames - 1];

        for ($index = 0; $index <= 24; $index++) {
            $samples[] = intdiv(($frames - 1) * $index, 24);
        }

        return count(array_unique($samples));
    }

    /**
     * Reads the check report the executor wrote beside the frames of a run (report.json), with its key frames.
     *
     * @param  string  $dir  the directory of the run
     * @param  int  $frames  the pinned frame count of the run
     * @param  int  $width  the pinned width of a frame
     * @param  int  $height  the pinned height of a frame
     * @return array{report: ?array<string, mixed>, problem: ?string, keyframes: list<string>} the report as decoded arrays (null when the run wrote none: a legacy shot), why it is not a report of that run (another format, layers that are not {ok, problems}, a key frame outside the frames, missing on disk or not a PNG of the pinned size), and the absolute paths of its key frames in frame order
     */
    public static function report(string $dir, int $frames, int $width, int $height): array
    {
        $file = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.self::REPORT_FILE;

        if (! is_file($file)) {
            return ['report' => null, 'problem' => null, 'keyframes' => []];
        }

        $report = json_decode((string) file_get_contents($file), true);
        $refuse = static fn (string $problem): array => ['report' => is_array($report) ? $report : null, 'problem' => $problem, 'keyframes' => []];

        if (! is_array($report) || ! in_array($report['format'] ?? null, self::REPORT_FORMATS, true)) {
            return $refuse('report.json không phải báo cáo kiểm của bộ xuất ('.implode(', ', self::REPORT_FORMATS).').');
        }

        foreach (['data', 'executable', 'performance'] as $layer) {
            if (! is_bool($report['layers'][$layer]['ok'] ?? null) || ! is_array($report['layers'][$layer]['problems'] ?? null)) {
                return $refuse('report.json thiếu lớp kiểm '.$layer.' {ok, problems}.');
            }
        }

        $paths = [];

        foreach ((array) ($report['keyframes'] ?? []) as $index => $keyframe) {
            $frame = is_array($keyframe) ? ($keyframe['frame'] ?? null) : null;

            if (! is_int($frame) || $frame < 0 || $frame >= $frames || ($keyframe['file'] ?? null) !== sprintf(self::KEYFRAME_FILE, $frame)) {
                return $refuse('Khung chính '.$index.' của report.json không phải một khung 0..'.($frames - 1).' của lượt xuất với tên file đúng mẫu.');
            }

            $path = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.sprintf(self::KEYFRAME_FILE, $frame);
            $size = is_file($path) ? self::pngSize($path) : null;

            if ($size !== [$width, $height]) {
                return $refuse('Khung chính '.sprintf(self::KEYFRAME_FILE, $frame).' '.($size === null ? 'không có trên đĩa hoặc không phải PNG' : 'cỡ '.$size[0].'×'.$size[1]).', cần PNG '.$width.'×'.$height.'.');
            }

            $paths[$frame] = $path;
        }

        ksort($paths);

        return ['report' => $report, 'problem' => null, 'keyframes' => array_values($paths)];
    }

    /**
     * @return ?array{0: int, 1: int} the width and height a PNG declares in its IHDR chunk, null when the file is no PNG
     */
    public static function pngSize(string $file): ?array
    {
        $head = (string) @file_get_contents($file, false, null, 0, 24);

        if (strlen($head) < 24 || substr($head, 0, 8) !== "\x89PNG\r\n\x1a\n" || substr($head, 12, 4) !== 'IHDR') {
            return null;
        }

        $size = unpack('Nwidth/Nheight', substr($head, 16, 8));

        return [(int) $size['width'], (int) $size['height']];
    }

    /**
     * @return ?array<string, mixed> the event of one progress line of the executor, null for any other line
     */
    public static function parseLine(string $line): ?array
    {
        $text = trim($line);

        if ($text === '' || $text[0] !== '{') {
            return null;
        }

        $event = json_decode($text, true);

        return is_array($event) && ($event['protocol'] ?? null) === self::PROTOCOL && is_string($event['event'] ?? null) ? $event : null;
    }

    /**
     * @return bool whether a binary given as a path is a file, or one given as a bare name is found on PATH
     */
    private static function executableExists(string $binary): bool
    {
        if ($binary === '') {
            return false;
        }

        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            return is_file($binary);
        }

        return (new ExecutableFinder)->find($binary) !== null;
    }

    /**
     * @return ?int the major version of Node at $node, null when it does not run
     */
    private function nodeMajor(string $node): ?int
    {
        try {
            $process = new Process([$node, '-e', 'process.stdout.write(process.versions.node)']);
            $process->setTimeout(20);
            $process->run();
        } catch (Throwable) {
            return null;
        }

        return $process->isSuccessful() && preg_match('/^(\d+)\./', trim($process->getOutput()), $match) === 1 ? (int) $match[1] : null;
    }
}
