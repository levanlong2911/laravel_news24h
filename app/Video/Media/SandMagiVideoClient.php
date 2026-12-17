<?php

namespace App\Video\Media;

use App\Video\Render\Enums\RenderFailureClass;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The one place that knows the endpoints, the auth, the rate limits and the shape of the answers of Sand.ai (MAGI-2, API v2). It uploads
 * the media of a request one by one, creates the generation once, retrieves it by its id and downloads the file; it decides nothing about
 * approval, the choice of a shot or the state of a render. A generation is never created twice: an answer that may have reached Sand without
 * an id read back is ambiguous, and so is a 5xx of the create, which the documentation forbids to send again. Every upload, create and
 * retrieve of this application first takes its turn in the window Sand counts for the whole organization (takeSlot()), shared through the
 * cache by every worker, so calls started together wait for their turn instead of being refused.
 */
final class SandMagiVideoClient
{
    /** @var string the request a moto clip freezes for MAGI-2: one reference video, the identity images and the prompt */
    public const PAYLOAD_VERSION = 'sand-magi2-reference-to-video-v1';

    public const REFERENCE_VIDEO = 'reference_video';

    public const REFERENCE_IMAGE = 'reference_image';

    /** @var list<string> the statuses of a generation Sand is still working on */
    public const RUNNING = ['queued', 'processing'];

    /** @var string the calls Sand counts in one window for the whole organization, each under its own limit */
    public const UPLOAD = 'upload';

    public const CREATE = 'create';

    public const RETRIEVE = 'retrieve';

    private const RATE_KEY = 'video:sand:rate:';

    private const RATE_LOCK_SECONDS = 10;

    private const ALLOWED_MIME = 'video/mp4';

    private const MAX_REDIRECTS = 3;

    /**
     * @param  int  $uploadTimeoutSeconds  the time every upload of one request shares, waits for a turn included; also the deadline one download shares across its redirects and the reading of its body
     * @param  list<string>  $downloadHosts  the hosts a result may be downloaded from, each matched as the host itself or any of its subdomains
     * @param  array{window_seconds: int, upload: int, create: int, retrieve: int}  $rateLimits  how many calls of each kind Sand takes in one window for the organization
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly FilesystemFactory $storage,
        private readonly CacheRepository $cache,
        private readonly ?string $apiKey,
        private readonly string $baseUrl,
        private readonly string $disk,
        private readonly int $timeoutSeconds,
        private readonly int $uploadTimeoutSeconds,
        private readonly int $maxBytes,
        private readonly array $downloadHosts,
        private readonly array $rateLimits,
    ) {}

    /** @return bool whether a key is configured: without one MAGI-2 is shown as not usable and nothing is sent */
    public function configured(): bool
    {
        return trim((string) $this->apiKey) !== '';
    }

    /** @return int the moment, in Unix seconds, the uploads of a request started now must be done by: they share uploadTimeoutSeconds */
    public function uploadDeadline(): int
    {
        return Carbon::now()->getTimestamp() + $this->uploadTimeoutSeconds;
    }

    /** @return int the moment, in Unix seconds, a create started now may wait for its turn until: one window of the create limit */
    public function createDeadline(): int
    {
        return Carbon::now()->getTimestamp() + $this->windowSeconds();
    }

    /**
     * Uploads one medium of a request. It waits for its turn in the upload window, and after a 429 for the time Sand names, as long as the
     * upload can still end by $deadline; an upload refused or broken creates nothing, so it may be made again.
     *
     * @param  array{type: string, bytes: string, mime: string, filename: string, sha256: string}  $item  a reference video or image, read again and checked against its pinned hash by the caller
     * @param  int  $deadline  uploadDeadline() of the request
     * @return array{asset_id: ?string, failure: ?RenderFailureClass, error: ?string} the id Sand gave the asset, as its decimal digits, or why it was not uploaded
     */
    public function uploadAsset(array $item, int $deadline): array
    {
        if (! $this->configured()) {
            return ['asset_id' => null, 'failure' => RenderFailureClass::AUTHENTICATION, 'error' => 'SAND_API_KEY chưa cấu hình'];
        }

        if (! in_array($item['type'], [self::REFERENCE_VIDEO, self::REFERENCE_IMAGE], true) || ! hash_equals((string) $item['sha256'], hash('sha256', (string) $item['bytes']))) {
            return ['asset_id' => null, 'failure' => RenderFailureClass::ARTIFACT_INTEGRITY, 'error' => 'tệp không đúng loại hoặc khác hash đã đóng băng'];
        }

        while (true) {
            $left = $deadline - Carbon::now()->getTimestamp();

            if ($left < 1) {
                return ['asset_id' => null, 'failure' => RenderFailureClass::TRANSIENT_NETWORK, 'error' => 'hết '.$this->uploadTimeoutSeconds.' s dành cho các lần tải lên'];
            }

            $wait = $this->takeSlot(self::UPLOAD);

            if ($wait === 0) {
                $uploaded = $this->upload($item, min($left, $this->uploadTimeoutSeconds));

                if ($uploaded['failure'] !== RenderFailureClass::RATE_LIMIT) {
                    return array_intersect_key($uploaded, array_flip(['asset_id', 'failure', 'error']));
                }

                $wait = $uploaded['retry_after'];
            }

            if (Carbon::now()->getTimestamp() + $wait >= $deadline) {
                return ['asset_id' => null, 'failure' => RenderFailureClass::RATE_LIMIT, 'error' => 'còn phải chờ '.$wait.' s tới lượt tải lên của Sand, quá '.$this->uploadTimeoutSeconds.' s dành cho các lần tải lên'];
            }

            Sleep::for($wait)->seconds();
        }
    }

    /**
     * Waits for the turn of a create in the create window, as long as $deadline allows, and takes it; the caller creates right after.
     *
     * @param  int  $deadline  createDeadline()
     * @return ?string null once the turn is taken, else why the create could not have one in time
     */
    public function reserveCreate(int $deadline): ?string
    {
        while (true) {
            $wait = $this->takeSlot(self::CREATE);

            if ($wait === 0) {
                return null;
            }

            if (Carbon::now()->getTimestamp() + $wait >= $deadline) {
                return 'Sand đã nhận đủ '.$this->limitOf(self::CREATE).' lệnh tạo trong '.$this->windowSeconds().' s của tổ chức, còn phải chờ '.$wait.' s';
            }

            Sleep::for($wait)->seconds();
        }
    }

    /**
     * Creates the generation from the uploaded media, once its turn was taken (reserveCreate()). A 429 is Sand refusing the request before
     * making anything, so after the time it names, a new turn is taken and it is sent again while $deadline allows; every other answer is
     * final: an id is the generation, a lost answer, a 2xx without an id or a 5xx are ambiguous and never sent again, any other error
     * created nothing.
     *
     * @param  array<string, mixed>  $entry  the registry entry of the model
     * @param  array{text: string, duration: int, aspect_ratio: string, resolution: string, generate_audio: bool, enhance_prompt: bool}  $request  what the generation is asked for, as the request froze it
     * @param  list<array{type: string, sha256: string, bytes: int, asset_id: string}>  $assets  the uploaded media in the order they are sent
     * @param  int  $deadline  the createDeadline() the turn was reserved under
     * @return array{ok: bool, ambiguous: bool, job_id: ?string, request_id: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string} the generation id with the asset ids and the body sent (response), or why nothing was created
     */
    public function create(array $entry, array $request, array $assets, int $deadline): array
    {
        if (! $this->configured()) {
            return $this->submitFail(RenderFailureClass::AUTHENTICATION, 'SAND_API_KEY chưa cấu hình — chưa tạo generation.', ['assets' => $assets]);
        }

        $body = self::body($entry, $request, $assets);
        $sent = ['assets' => $assets, 'request' => $body];

        while (true) {
            try {
                $response = $this->http->withToken((string) $this->apiKey)->asJson()->acceptJson()->timeout($this->timeoutSeconds)->post($this->url('/v2/generations'), $body);
            } catch (ConnectionException $e) {
                return $this->ambiguous('mất kết nối sau khi gửi tạo generation ('.Str::limit($e->getMessage(), 200).')', $assets);
            }

            $decoded = self::decode($response->body());
            $id = self::generationId($decoded);

            if ($id !== null) {
                return ['ok' => true, 'ambiguous' => false, 'job_id' => $id, 'request_id' => $response->header('x-request-id') ?: null, 'response' => $sent + ['generation' => $decoded, 'status' => $response->status()], 'failure' => null, 'error' => null];
            }

            if ($response->successful()) {
                return $this->ambiguous('Sand trả '.$response->status().' nhưng không có id generation', $assets);
            }

            if ($response->serverError()) {
                return $this->ambiguous('Sand trả '.$response->status().' khi tạo generation — tài liệu cấm tự gửi lại sau 5xx', $assets);
            }

            if ($response->status() !== 429) {
                return $this->submitFail(self::classify($response), self::message('Sand tạo generation', $response, $decoded).' — chưa tạo generation.', $sent);
            }

            $wait = $this->retryAfter($response);

            if (Carbon::now()->getTimestamp() + $wait >= $deadline) {
                return $this->submitFail(RenderFailureClass::RATE_LIMIT, self::message('Sand tạo generation', $response, $decoded).' — Sand từ chối vì hạn mức, chưa tạo generation; còn phải chờ '.$wait.' s, quá hạn chờ.', $sent);
            }

            Sleep::for($wait)->seconds();
            $turn = $this->reserveCreate($deadline);

            if ($turn !== null) {
                return $this->submitFail(RenderFailureClass::RATE_LIMIT, $turn.' — chưa tạo generation.', $sent);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{ok: bool, done: bool, video_uri: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string, status?: ?string, retry_after?: int} queued and processing are still running; succeeded gives the download address; failed and canceled end the job with the code Sand gave; an unreachable Sand, a 5xx, a 429 or a retrieve that must wait for its turn in the window say nothing of the job, and retry_after names the seconds before the next one may be asked
     */
    public function poll(array $entry, string $jobId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $jobId) !== 1) {
            return ['ok' => false, 'done' => true, 'video_uri' => null, 'response' => [], 'failure' => RenderFailureClass::INVALID_REQUEST, 'error' => 'id generation không hợp lệ: '.Str::limit($jobId, 80), 'status' => null];
        }

        $wait = $this->takeSlot(self::RETRIEVE);

        if ($wait > 0) {
            return $this->pollFail(RenderFailureClass::RATE_LIMIT, 'chờ '.$wait.' s tới lượt hỏi Sand trong hạn mức chung — chưa hỏi', []) + ['retry_after' => $wait];
        }

        try {
            $response = $this->http->withToken((string) $this->apiKey)->acceptJson()->timeout($this->timeoutSeconds)->get($this->url('/v2/generations/'.$jobId));
        } catch (ConnectionException $e) {
            return $this->pollFail(RenderFailureClass::TRANSIENT_NETWORK, 'không nối được Sand để hỏi generation: '.Str::limit($e->getMessage(), 200), []);
        }

        $body = self::decode($response->body());

        if ($response->failed()) {
            return $this->pollFail(self::classify($response), self::message('Sand hỏi generation', $response, $body), $body) + ($response->status() === 429 ? ['retry_after' => $this->retryAfter($response)] : []);
        }

        $status = is_string($body['status'] ?? null) ? $body['status'] : null;
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $reason = trim((string) ($error['code'] ?? '').' '.(string) ($error['message'] ?? ''));
        $url = $body['output']['videoUrl'] ?? null;

        return match (true) {
            in_array($status, self::RUNNING, true) => ['ok' => true, 'done' => false, 'video_uri' => null, 'response' => $body, 'failure' => null, 'error' => null, 'status' => $status],
            $status === 'succeeded' && is_string($url) && $url !== '' => ['ok' => true, 'done' => true, 'video_uri' => $url, 'response' => $body, 'failure' => null, 'error' => null, 'status' => $status],
            $status === 'succeeded' => ['ok' => false, 'done' => true, 'video_uri' => null, 'response' => $body, 'failure' => RenderFailureClass::ARTIFACT_INTEGRITY, 'error' => 'Sand báo succeeded nhưng không có output.videoUrl', 'status' => $status],
            $status === 'failed' => ['ok' => false, 'done' => true, 'video_uri' => null, 'response' => $body, 'failure' => RenderFailureClass::INVALID_REQUEST, 'error' => 'Sand báo generation failed: '.($reason !== '' ? Str::limit($reason, 300) : 'không có mã lỗi'), 'status' => $status],
            $status === 'canceled' => ['ok' => false, 'done' => true, 'video_uri' => null, 'response' => $body, 'failure' => RenderFailureClass::INVALID_REQUEST, 'error' => 'Sand đã huỷ generation (canceled)'.($reason !== '' ? ': '.Str::limit($reason, 300) : ''), 'status' => $status],
            default => ['ok' => false, 'done' => true, 'video_uri' => null, 'response' => $body, 'failure' => RenderFailureClass::INVALID_REQUEST, 'error' => 'Sand trả status lạ: '.json_encode($status), 'status' => $status],
        };
    }

    /**
     * @return array{ok: bool, sha256: ?string, bytes: int, mime: ?string, local_path: ?string, failure: ?RenderFailureClass, error: ?string} the file written to the video disk at $path with a local copy for the checks; the download sends no key, only https on an allowed host, at most MAX_REDIRECTS redirects, streamed under the byte limit, and a body that is an MP4; the whole download, every redirect and the reading of the body, shares one deadline of uploadTimeoutSeconds: each request is given only the time left to it, and an answer or a part of the body that comes after it is not taken (TRANSIENT_NETWORK, nothing kept), so the poll fetches it again later from the same generation
     */
    public function download(string $uri, string $path): array
    {
        $deadline = Carbon::now()->getTimestamp() + $this->uploadTimeoutSeconds;
        $temp = tempnam(sys_get_temp_dir(), 'sand_');

        if ($temp === false) {
            return $this->downloadFail(RenderFailureClass::INTERNAL, 'không tạo được file tạm');
        }

        $current = $uri;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $rejected = $this->rejectUrl($current);

            if ($rejected !== null) {
                @unlink($temp);

                return $this->downloadFail(RenderFailureClass::ARTIFACT_INTEGRITY, $rejected);
            }

            $left = $deadline - Carbon::now()->getTimestamp();

            if ($left <= 0) {
                @unlink($temp);

                return $this->lateDownload();
            }

            try {
                $response = $this->http->withoutRedirecting()->withOptions(['stream' => true])->timeout($left)->get($current);
            } catch (ConnectionException|TransferException $e) {
                @unlink($temp);

                return $this->downloadFail(RenderFailureClass::TRANSIENT_NETWORK, 'đứt khi tải: '.Str::limit($e->getMessage(), 200));
            }

            if (Carbon::now()->getTimestamp() > $deadline) {
                $response->toPsrResponse()->getBody()->close();
                @unlink($temp);

                return $this->lateDownload();
            }

            if ($response->redirect()) {
                $current = (string) $response->header('Location');

                continue;
            }

            $problem = $this->spill($response, $temp, $deadline);

            if ($problem !== null) {
                @unlink($temp);

                return $problem;
            }

            $handle = fopen($temp, 'rb');

            if ($handle === false) {
                @unlink($temp);

                return $this->downloadFail(RenderFailureClass::INTERNAL, 'không đọc được file tạm');
            }

            $written = $this->storage->disk($this->disk)->writeStream($path, $handle);

            if (is_resource($handle)) {
                fclose($handle);
            }

            if ($written === false) {
                @unlink($temp);

                return $this->downloadFail(RenderFailureClass::INTERNAL, 'không ghi được vào disk '.$this->disk);
            }

            return ['ok' => true, 'sha256' => (string) hash_file('sha256', $temp), 'bytes' => (int) filesize($temp), 'mime' => self::ALLOWED_MIME, 'local_path' => $temp, 'failure' => null, 'error' => null];
        }

        @unlink($temp);

        return $this->downloadFail(RenderFailureClass::ARTIFACT_INTEGRITY, 'quá nhiều redirect');
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array{text: string, duration: int, aspect_ratio: string, resolution: string, generate_audio: bool, enhance_prompt: bool}  $request
     * @param  list<array{type: string, asset_id: string}>  $assets  the uploaded media in the order they are sent
     * @return array<string, mixed> the body of POST /v2/generations: the prompt first, then every medium by its asset id in order, the duration in whole seconds, the frame, 1080p, no prompt enhancement and the audio the policy asks for; no seed
     */
    public static function body(array $entry, array $request, array $assets): array
    {
        $parts = [['type' => 'text', 'text' => (string) $request['text']]];

        foreach ($assets as $asset) {
            $parts[] = $asset['type'] === self::REFERENCE_VIDEO
                ? ['type' => self::REFERENCE_VIDEO, 'video' => ['assetId' => (string) $asset['asset_id']]]
                : ['type' => self::REFERENCE_IMAGE, 'image' => ['assetId' => (string) $asset['asset_id']]];
        }

        return [
            'model' => (string) $entry['model'],
            'parts' => $parts,
            'duration' => (int) $request['duration'],
            'aspectRatio' => (string) $request['aspect_ratio'],
            'resolution' => (string) $request['resolution'],
            'enhancePrompt' => (bool) $request['enhance_prompt'],
            'generateAudio' => (bool) $request['generate_audio'],
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded  an answer of Sand decoded with large integers kept as strings
     * @return ?string the id of the generation an answer names: the id of a created generation, or details.generation_id of an error that says the generation exists
     */
    public static function generationId(array $decoded): ?string
    {
        $id = $decoded['id'] ?? $decoded['details']['generation_id'] ?? null;

        return self::wholeId($id);
    }

    /** @return ?string an id given as a JSON number or string, as its decimal digits: a number beyond 64 bits is read as a string, never as a float */
    public static function wholeId(mixed $id): ?string
    {
        return match (true) {
            is_int($id) && $id > 0 => (string) $id,
            is_string($id) && preg_match('/^[1-9][0-9]{0,24}$/', $id) === 1 => $id,
            default => null,
        };
    }

    /** @return array<string, mixed> a JSON answer with every integer too large for PHP kept as its digits */
    public static function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array{type: string, bytes: string, mime: string, filename: string, sha256: string}  $item
     * @param  int  $timeoutSeconds  what is left of the time the uploads of the request share
     * @return array{asset_id: ?string, failure: ?RenderFailureClass, error: ?string, retry_after: int} retry_after names the seconds Sand asks to wait after a 429, else 0
     */
    private function upload(array $item, int $timeoutSeconds): array
    {
        try {
            $response = $this->http->withToken((string) $this->apiKey)->acceptJson()->timeout($timeoutSeconds)
                ->attach('file', (string) $item['bytes'], (string) $item['filename'], ['Content-Type' => (string) $item['mime']])
                ->post($this->url('/v1/assets'));
        } catch (ConnectionException $e) {
            return ['asset_id' => null, 'failure' => RenderFailureClass::TRANSIENT_NETWORK, 'error' => 'mất kết nối khi tải lên: '.Str::limit($e->getMessage(), 200), 'retry_after' => 0];
        }

        $decoded = self::decode($response->body());

        if ($response->failed()) {
            return ['asset_id' => null, 'failure' => self::classify($response), 'error' => self::message('Sand upload', $response, $decoded), 'retry_after' => $response->status() === 429 ? $this->retryAfter($response) : 0];
        }

        $id = self::wholeId($decoded['id'] ?? null);

        return $id === null
            ? ['asset_id' => null, 'failure' => RenderFailureClass::INVALID_REQUEST, 'error' => 'Sand nhận tệp nhưng không trả id asset', 'retry_after' => 0]
            : ['asset_id' => $id, 'failure' => null, 'error' => null, 'retry_after' => 0];
    }

    /**
     * Counts a call of $kind in the window Sand keeps for the whole organization. The calls of the last window are kept in the cache under
     * a lock, so every worker of this application reads and adds to the same list; a call is counted only when the list holds fewer than
     * the limit, and the window slides with each call instead of restarting on the minute.
     *
     * @param  string  $kind  UPLOAD, CREATE or RETRIEVE
     * @return int 0 when the call was counted and may be made now, else the seconds until the oldest call counted leaves the window
     */
    private function takeSlot(string $kind): int
    {
        $limit = $this->limitOf($kind);
        $windowMs = $this->windowSeconds() * 1000;
        $key = self::RATE_KEY.$kind;
        $count = function () use ($key, $limit, $windowMs): int {
            $now = (int) Carbon::now()->getPreciseTimestamp(3);
            $calls = array_values(array_filter((array) $this->cache->get($key, []), static fn (mixed $at): bool => is_int($at) && $at > $now - $windowMs));

            if ($limit > 0 && count($calls) >= $limit) {
                return max(1, (int) ceil((min($calls) + $windowMs - $now) / 1000));
            }

            $calls[] = $now;
            $this->cache->put($key, $calls, intdiv($windowMs, 1000) + 1);

            return 0;
        };
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            return $count();
        }

        try {
            return (int) $store->lock($key.':lock', self::RATE_LOCK_SECONDS)->block(self::RATE_LOCK_SECONDS, $count);
        } catch (LockTimeoutException) {
            return 1;
        }
    }

    /** @return int the seconds Sand asks to wait after a 429: its Retry-After in seconds or as a date, else one window */
    private function retryAfter(Response $response): int
    {
        $header = trim((string) $response->header('Retry-After'));
        $at = $header === '' || ctype_digit($header) ? false : strtotime($header);
        $seconds = match (true) {
            ctype_digit($header) => (int) $header,
            $at !== false => $at - Carbon::now()->getTimestamp(),
            default => $this->windowSeconds(),
        };

        return max(1, $seconds);
    }

    private function windowSeconds(): int
    {
        return max(1, (int) ($this->rateLimits['window_seconds'] ?? 60));
    }

    private function limitOf(string $kind): int
    {
        return (int) ($this->rateLimits[$kind] ?? 0);
    }

    /** @return ?array{ok: bool, sha256: ?string, bytes: int, mime: ?string, local_path: ?string, failure: ?RenderFailureClass, error: ?string} why the body is not taken, null once it is in $temp whole (as long as its Content-Length says, when it says) as an MP4 within the limit; a body cut while it is read, or a part of it that comes after $deadline, is TRANSIENT_NETWORK, so the poll that downloads it tries again later from the same generation; the stream and $temp are closed whatever happens, and the caller removes $temp */
    private function spill(Response $response, string $temp, int $deadline): ?array
    {
        if ($response->failed()) {
            return $this->downloadFail(self::classify($response), 'tải thất bại: '.$response->status());
        }

        $out = fopen($temp, 'wb');

        if ($out === false) {
            return $this->downloadFail(RenderFailureClass::INTERNAL, 'không mở được file tạm để ghi');
        }

        $stream = $response->toPsrResponse()->getBody();
        $written = 0;

        try {
            while (! $stream->eof()) {
                $chunk = $stream->read(1048576);

                if (Carbon::now()->getTimestamp() > $deadline) {
                    return $this->lateDownload();
                }

                if ($chunk === '' && $stream->eof()) {
                    break;
                }

                if ($chunk === '') {
                    return $this->downloadFail(RenderFailureClass::TRANSIENT_NETWORK, 'luồng tải về dừng giữa chừng sau '.$written.' byte');
                }

                $written += strlen($chunk);

                if ($written > $this->maxBytes) {
                    return $this->downloadFail(RenderFailureClass::ARTIFACT_INTEGRITY, 'file vượt giới hạn '.$this->maxBytes.' byte');
                }

                fwrite($out, $chunk);
            }
        } catch (RuntimeException|TransferException $e) {
            return $this->downloadFail(RenderFailureClass::TRANSIENT_NETWORK, 'đứt khi đọc nội dung tải về sau '.$written.' byte: '.Str::limit($e->getMessage(), 200));
        } finally {
            fclose($out);
            $stream->close();
        }

        $declared = trim($response->header('Content-Length'));

        if (ctype_digit($declared) && (int) $declared !== $written) {
            return $this->downloadFail(RenderFailureClass::TRANSIENT_NETWORK, 'tải dở: nhận '.$written.' / '.$declared.' byte');
        }

        $size = (int) filesize($temp);

        return match (true) {
            $size <= 0 => $this->downloadFail(RenderFailureClass::ARTIFACT_INTEGRITY, 'file tải về rỗng'),
            substr((string) file_get_contents($temp, false, null, 0, 12), 4, 4) !== 'ftyp' => $this->downloadFail(RenderFailureClass::ARTIFACT_INTEGRITY, 'file tải về không có hộp ftyp của MP4'),
            default => null,
        };
    }

    private function rejectUrl(string $url): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return 'chỉ nhận https, thấy: '.(is_array($parts) ? ($parts['scheme'] ?? '-') : '-');
        }

        foreach ($this->downloadHosts as $allowed) {
            $allowed = strtolower(trim($allowed));

            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return null;
            }
        }

        return 'host tải ngoài danh sách cho phép (video.sand.download_hosts): '.($host !== '' ? $host : '-');
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').$path;
    }

    /** @param  array<string, mixed>  $decoded */
    private static function message(string $what, Response $response, array $decoded): string
    {
        $code = is_string($decoded['code'] ?? null) ? $decoded['code'] : '';
        $text = is_string($decoded['message'] ?? null) ? $decoded['message'] : $response->body();

        return trim($what.' '.$response->status().' '.$code).': '.Str::limit($text, 300);
    }

    private static function classify(Response $response): RenderFailureClass
    {
        return match (true) {
            in_array($response->status(), [401, 403], true) => RenderFailureClass::AUTHENTICATION,
            $response->status() === 429 => RenderFailureClass::RATE_LIMIT,
            $response->serverError() => RenderFailureClass::PROVIDER_5XX,
            default => RenderFailureClass::INVALID_REQUEST,
        };
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{ok: bool, ambiguous: bool, job_id: ?string, request_id: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string}
     */
    private function submitFail(RenderFailureClass $class, string $message, array $response): array
    {
        return ['ok' => false, 'ambiguous' => false, 'job_id' => null, 'request_id' => null, 'response' => $response, 'failure' => $class, 'error' => $message];
    }

    /**
     * @param  list<array{type: string, asset_id: string}>  $assets
     * @return array{ok: bool, ambiguous: bool, job_id: ?string, request_id: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string} the asset ids are named in the message, which the render keeps, so the reconciliation knows which media the unknown generation read
     */
    private function ambiguous(string $message, array $assets): array
    {
        $named = implode(', ', array_map(static fn (array $asset): string => $asset['type'].' '.$asset['asset_id'], $assets));

        return ['ok' => false, 'ambiguous' => true, 'job_id' => null, 'request_id' => null, 'response' => ['assets' => $assets], 'failure' => RenderFailureClass::AMBIGUOUS_PROVIDER_OUTCOME, 'error' => $message.($named !== '' ? ' · asset đã tải: '.$named : '').' — không tự gửi lại; đối soát trên Sand trước khi đóng lượt.'];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{ok: bool, done: bool, video_uri: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string}
     */
    private function pollFail(RenderFailureClass $class, string $message, array $response): array
    {
        return ['ok' => false, 'done' => false, 'video_uri' => null, 'response' => $response, 'failure' => $class, 'error' => $message];
    }

    /** @return array{ok: bool, sha256: ?string, bytes: int, mime: ?string, local_path: ?string, failure: ?RenderFailureClass, error: ?string} a download past its shared deadline */
    private function lateDownload(): array
    {
        return $this->downloadFail(RenderFailureClass::TRANSIENT_NETWORK, 'quá hạn '.$this->uploadTimeoutSeconds.' s của lượt tải (tính cả redirect và đọc nội dung) — bỏ phần đã nhận, tải lại ở lượt poll sau');
    }

    /** @return array{ok: bool, sha256: ?string, bytes: int, mime: ?string, local_path: ?string, failure: ?RenderFailureClass, error: ?string} */
    private function downloadFail(RenderFailureClass $class, string $message): array
    {
        return ['ok' => false, 'sha256' => null, 'bytes' => 0, 'mime' => null, 'local_path' => null, 'failure' => $class, 'error' => $message];
    }
}
