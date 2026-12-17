<?php

namespace App\Video\Media;

use App\Video\Render\Enums\RenderFailureClass;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Throwable;

final class GeminiOmniVideoClient
{
    public const PAYLOAD_VERSION = 'omni-reference-v1';

    /** @var string the body of an Omni video edit: the source video first (a Files API uri, or its bytes inline), then the images, then the prompt; the output follows the length of the source, so no duration is asked for */
    public const EDIT_PAYLOAD_VERSION = 'omni-edit-video-v1';

    /** @var string the body of a new Omni video made from one reference video and reference images: the reference video first (a Files API uri), then the images, then the prompt; the length of the new video is asked for and is not the length of the reference video */
    public const REFERENCE_VIDEO_PAYLOAD_VERSION = 'omni-reference-video-v1';

    /** @var string the one task a request of REFERENCE_VIDEO_PAYLOAD_VERSION names */
    public const REFERENCE_VIDEO_TASK = 'reference_to_video';

    /** @var string the source video of an edit goes up through the Files API (resumable upload) and is sent by its uri once it is ACTIVE */
    public const VIDEO_FILES_API = 'files_api';

    /** @var string the source video of an edit is sent as base64 in the body */
    public const VIDEO_INLINE = 'inline';

    /** @var string the state of an uploaded file the model can read */
    public const FILE_ACTIVE = 'ACTIVE';

    /** @var string the state of an uploaded file the provider could not process */
    public const FILE_FAILED = 'FAILED';

    private const FILE_NAME = '#^files/[A-Za-z0-9_-]+$#';

    private const FILE_PATTERN = '#/files/([A-Za-z0-9_-]+)#';

    private const OUTPUT_STEP = 'model_output';

    public const EXTEND_TASK = 'extend';

    private const SCRUB_FROM_CHARS = 256;

    /**
     * @param  list<string>  $downloadHosts
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly GeminiVeoVideoClient $files,
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds,
        private readonly int $pollTimeoutSeconds,
        private readonly array $downloadHosts,
    ) {}

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<array{mime: string, base64: string}>  $images
     * @param  array{aspect_ratio: string, resolution: string, duration?: string}  $output  duration, such as "3s", only for a model whose length is a request field
     * @return array<string, mixed>
     */
    public static function payload(array $entry, array $images, string $prompt, array $output): array
    {
        $task = $entry['controls']['task'] ?? null;

        return self::request($entry, $images, $prompt, $output, is_string($task) ? $task : null);
    }

    /**
     * @param  array<string, mixed>  $spec  the frozen request of an Omni render
     * @param  list<array{mime: string, base64: string}>  $images  the images it froze, in their order
     * @return array<string, mixed> the body the render sends: the prompt word for word, the images in the frozen order, the frame, resolution and length it froze, and its task only when it froze one
     */
    public static function specPayload(array $spec, array $images): array
    {
        return self::payload(['model' => (string) $spec['model'], 'controls' => ['task' => $spec['task'] ?? null]], $images, (string) $spec['compiled_prompt']['prompt'], [
            'aspect_ratio' => (string) $spec['aspect_ratio'],
            'resolution' => (string) $spec['resolution'],
            ...(is_string($spec['response_duration'] ?? null) ? ['duration' => $spec['response_duration']] : []),
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<array{mime: string, base64: string}>  $images
     * @param  array{aspect_ratio: string, resolution: string}  $output
     * @return array<string, mixed>
     */
    public static function extendPayload(array $entry, string $previousInteractionId, array $images, string $prompt, array $output): array
    {
        return ['previous_interaction_id' => $previousInteractionId] + self::request($entry, $images, $prompt, $output, self::EXTEND_TASK);
    }

    /**
     * @param  array<string, mixed>  $entry  the registry entry, or model and controls as a request froze them
     * @param  array{mime: string, uri?: string, base64?: string}  $video  the source video: the uri of an ACTIVE Files API file, or its bytes as base64
     * @param  list<array{mime: string, base64: string}>  $images  the identity images, in their order
     * @param  array{aspect_ratio: string, resolution: string}  $output
     * @param  ?string  $task  the task to send; null sends no generation_config, so the prompt alone asks for the edit
     * @return array<string, mixed> the body of an Omni video edit (EDIT_PAYLOAD_VERSION): the video, the images, the prompt, the frame and resolution, uri delivery; no duration, since an edit keeps the length of its source
     */
    public static function editPayload(array $entry, array $video, array $images, string $prompt, array $output, ?string $task = null): array
    {
        return self::request($entry, $images, $prompt, ['aspect_ratio' => $output['aspect_ratio'], 'resolution' => $output['resolution']], $task, $video);
    }

    /**
     * @param  array<string, mixed>  $entry  the registry entry, or model and controls as a request froze them
     * @param  array{mime: string, uri: string}  $video  the reference video: the uri of an ACTIVE Files API file
     * @param  list<array{mime: string, base64: string}>  $images  the reference images, in their order
     * @param  array{aspect_ratio: string, resolution: string, duration: string}  $output  duration, such as "3s": the length of the new video, which is not the length of the reference video
     * @param  ?string  $task  the task to send; null sends no generation_config
     * @return array<string, mixed> the body of a new Omni video made from one reference video and reference images (REFERENCE_VIDEO_PAYLOAD_VERSION): the video, the images, the prompt, then the frame, the resolution and the length asked for, uri delivery
     */
    public static function referenceVideoPayload(array $entry, array $video, array $images, string $prompt, array $output, ?string $task): array
    {
        return self::request($entry, $images, $prompt, $output, $task, ['mime' => (string) $video['mime'], 'uri' => (string) $video['uri']]);
    }

    /**
     * @param  array<string, mixed>  $spec  the frozen request of an Omni edit render (provider_payload_version EDIT_PAYLOAD_VERSION)
     * @param  array{mime: string, uri?: string, base64?: string}  $video  the source video as it is sent now
     * @param  list<array{mime: string, base64: string}>  $images  the images it froze, in their order
     * @return array<string, mixed> the body the render sends: the source video, the images in the frozen order, the prompt word for word, the frame and resolution it froze, and its task only when it froze one
     */
    public static function specEditPayload(array $spec, array $video, array $images): array
    {
        return self::editPayload(['model' => (string) $spec['model']], $video, $images, (string) $spec['compiled_prompt']['prompt'], [
            'aspect_ratio' => (string) $spec['aspect_ratio'],
            'resolution' => (string) $spec['resolution'],
        ], is_string($spec['task'] ?? null) ? $spec['task'] : null);
    }

    /**
     * @param  array<string, mixed>  $spec  the frozen request of an Omni reference video render (provider_payload_version REFERENCE_VIDEO_PAYLOAD_VERSION)
     * @param  array{mime: string, uri: string}  $video  the reference video as it is sent now: the uri of its ACTIVE Files API file
     * @param  list<array{mime: string, base64: string}>  $images  the images it froze, in their order
     * @return array<string, mixed> the body the render sends, built by the one builder a probe of this body uses (referenceVideoPayload()): the reference video, the images in the frozen order, the prompt word for word, the frame, the resolution and the length it froze, and its task
     *
     * @throws \InvalidArgumentException when the request froze no length to ask for, another task than REFERENCE_VIDEO_TASK, or the video is not given by a uri: such a body is another kind of request and is never sent as this one
     */
    public static function specReferenceVideoPayload(array $spec, array $video, array $images): array
    {
        if (! is_string($spec['response_duration'] ?? null) || ($spec['task'] ?? null) !== self::REFERENCE_VIDEO_TASK || ! is_string($video['uri'] ?? null) || $video['uri'] === '') {
            throw new \InvalidArgumentException('Request Omni video tham chiếu cần thời lượng yêu cầu, task '.self::REFERENCE_VIDEO_TASK.' và video gửi bằng uri của Files API.');
        }

        return self::referenceVideoPayload(['model' => (string) $spec['model']], $video, $images, (string) $spec['compiled_prompt']['prompt'], [
            'aspect_ratio' => (string) $spec['aspect_ratio'],
            'resolution' => (string) $spec['resolution'],
            'duration' => $spec['response_duration'],
        ], self::REFERENCE_VIDEO_TASK);
    }

    /**
     * @param  array<string, mixed>  $entry  api_version of the request
     * @param  string  $bytes  the bytes of the video
     * @param  string  $displayName  the name the file is shown with at the provider
     * @return array{ok: bool, name: ?string, uri: ?string, state: ?string, expires_at: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string} the file the Files API made of the video by a resumable upload (start, then upload and finalize in one request): its name files/{id}, its uri, its state and when it expires; nothing is charged for an upload
     */
    public function uploadVideo(array $entry, string $bytes, string $mime, string $displayName): array
    {
        if (trim($this->apiKey) === '') {
            return $this->fileFail(RenderFailureClass::AUTHENTICATION, 'GEMINI_API_KEY chua cau hinh.', []);
        }

        if ($bytes === '') {
            return $this->fileFail(RenderFailureClass::ARTIFACT_INTEGRITY, 'video nguon rong.', []);
        }

        try {
            $start = $this->http
                ->withHeaders([
                    'x-goog-api-key' => $this->apiKey,
                    'X-Goog-Upload-Protocol' => 'resumable',
                    'X-Goog-Upload-Command' => 'start',
                    'X-Goog-Upload-Header-Content-Length' => (string) strlen($bytes),
                    'X-Goog-Upload-Header-Content-Type' => $mime,
                ])
                ->asJson()
                ->timeout($this->pollTimeoutSeconds)
                ->post(sprintf('%s/upload/%s/files', rtrim($this->baseUrl, '/'), $entry['api_version']), ['file' => ['display_name' => $displayName]]);
        } catch (ConnectionException $e) {
            return $this->fileFail(RenderFailureClass::TRANSIENT_NETWORK, 'khong mo duoc phien upload: '.Str::limit($e->getMessage(), 200), []);
        }

        if ($start->failed()) {
            return $this->fileFail($this->classify($start), sprintf('Files API start %d: %s', $start->status(), Str::limit((string) ($start->json('error.message') ?? $start->body()), 300)), self::scrub((array) $start->json()));
        }

        $url = (string) ($start->header('X-Goog-Upload-URL') ?: $start->header('x-goog-upload-url'));

        if ($url === '' || ! $this->trusted($url)) {
            return $this->fileFail(RenderFailureClass::INVALID_REQUEST, 'Files API khong tra dia chi upload hop le.', []);
        }

        try {
            $finish = $this->http
                ->withHeaders([
                    'x-goog-api-key' => $this->apiKey,
                    'X-Goog-Upload-Offset' => '0',
                    'X-Goog-Upload-Command' => 'upload, finalize',
                ])
                ->withBody($bytes, $mime)
                ->timeout($this->timeoutSeconds)
                ->post($url);
        } catch (ConnectionException $e) {
            return $this->fileFail(RenderFailureClass::TRANSIENT_NETWORK, 'dut khi upload video: '.Str::limit($e->getMessage(), 200), []);
        }

        $body = self::scrub((array) $finish->json());

        if ($finish->failed()) {
            return $this->fileFail($this->classify($finish), sprintf('Files API upload %d: %s', $finish->status(), Str::limit((string) ($finish->json('error.message') ?? $finish->body()), 300)), $body);
        }

        return $this->fileOf((array) ($body['file'] ?? []), $body);
    }

    /**
     * @param  array<string, mixed>  $entry  api_version of the request
     * @param  string  $name  files/{id}
     * @return array{ok: bool, name: ?string, uri: ?string, state: ?string, expires_at: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string} the file as the Files API holds it now; a file the provider no longer holds answers file_expired
     */
    public function fileState(array $entry, string $name): array
    {
        if (preg_match(self::FILE_NAME, $name) !== 1) {
            return $this->fileFail(RenderFailureClass::INVALID_REQUEST, 'ten file khong phai files/{id}: '.$name, []);
        }

        try {
            $response = $this->http
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->timeout($this->pollTimeoutSeconds)
                ->get(sprintf('%s/%s/%s', rtrim($this->baseUrl, '/'), $entry['api_version'], $name));
        } catch (ConnectionException $e) {
            return $this->fileFail(RenderFailureClass::TRANSIENT_NETWORK, 'khong hoi duoc trang thai file: '.Str::limit($e->getMessage(), 200), []);
        }

        $body = self::scrub((array) $response->json());

        if ($response->status() === 404) {
            return ['code' => 'file_expired'] + $this->fileFail(RenderFailureClass::INVALID_REQUEST, 'file '.$name.' khong con o Files API (het han hoac da xoa).', $body);
        }

        if ($response->failed()) {
            return $this->fileFail($this->classify($response), sprintf('Files API %d: %s', $response->status(), Str::limit((string) ($response->json('error.message') ?? $response->body()), 300)), $body);
        }

        return $this->fileOf($body, $body);
    }

    /**
     * @param  array<string, mixed>  $entry  api_version of the request
     * @param  string  $name  files/{id} of an uploaded video
     * @param  int  $timeoutSeconds  how long the file may stay PROCESSING
     * @param  int  $intervalMs  the wait between two reads of its state
     * @param  int  $marginSeconds  how long the file must still live once ACTIVE, so it does not expire before the model reads it
     * @param  ?\Closure(int): void  $sleep  how to wait the given milliseconds; usleep when null
     * @return array{ok: bool, name: ?string, uri: ?string, state: ?string, expires_at: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string, code: ?string} the file once ACTIVE with a uri that lives past the margin; else why not: file_failed (the provider could not process it), file_expired (gone or expiring within the margin), file_timeout (still processing at the deadline), or the failure of the read
     */
    public function waitForActive(array $entry, string $name, int $timeoutSeconds, int $intervalMs, int $marginSeconds = 600, ?\Closure $sleep = null): array
    {
        $sleep ??= static function (int $ms): void {
            usleep(max(0, $ms) * 1000);
        };
        $deadline = microtime(true) + max(0, $timeoutSeconds);

        while (true) {
            $file = $this->fileState($entry, $name);

            if (! $file['ok']) {
                return $file + ['code' => $file['code'] ?? 'file_state_failed'];
            }

            if ($file['state'] === self::FILE_FAILED) {
                return ['code' => 'file_failed'] + $this->fileFail(RenderFailureClass::INVALID_REQUEST, 'Files API khong xu ly duoc video (FAILED): '.Str::limit((string) json_encode($file['response']['error'] ?? null), 300), $file['response']);
            }

            if ($file['state'] === self::FILE_ACTIVE) {
                $expires = is_string($file['expires_at']) ? strtotime($file['expires_at']) : false;

                if ($file['uri'] === null || ! $this->trusted($file['uri'])) {
                    return ['code' => 'file_uri_invalid'] + $this->fileFail(RenderFailureClass::INVALID_REQUEST, 'file ACTIVE nhung uri khong hop le.', $file['response']);
                }

                if ($expires !== false && $expires <= time() + $marginSeconds) {
                    return ['code' => 'file_expired'] + $this->fileFail(RenderFailureClass::INVALID_REQUEST, 'file '.$name.' het han luc '.$file['expires_at'].' — truoc khi model kip doc.', $file['response']);
                }

                return $file + ['code' => null];
            }

            if (microtime(true) >= $deadline) {
                return ['code' => 'file_timeout'] + $this->fileFail(RenderFailureClass::TRANSIENT_NETWORK, sprintf('file %s van %s sau %d giay.', $name, (string) ($file['state'] ?? '?'), $timeoutSeconds), $file['response']);
            }

            $sleep($intervalMs);
        }
    }

    /**
     * @param  array<string, mixed>  $file  the file object of a Files API answer
     * @param  array<string, mixed>  $response  the whole answer, scrubbed
     * @return array{ok: bool, name: ?string, uri: ?string, state: ?string, expires_at: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string}
     */
    private function fileOf(array $file, array $response): array
    {
        $name = is_string($file['name'] ?? null) ? $file['name'] : null;

        if ($name === null || preg_match(self::FILE_NAME, $name) !== 1) {
            return $this->fileFail(RenderFailureClass::INVALID_REQUEST, 'Files API khong tra ten file hop le.', $response);
        }

        return [
            'ok' => true,
            'name' => $name,
            'uri' => is_string($file['uri'] ?? null) ? $file['uri'] : null,
            'state' => is_string($file['state'] ?? null) ? $file['state'] : null,
            'expires_at' => is_string($file['expirationTime'] ?? null) ? $file['expirationTime'] : null,
            'response' => $response,
            'failure' => null,
            'error' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{ok: bool, name: ?string, uri: ?string, state: ?string, expires_at: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string}
     */
    private function fileFail(RenderFailureClass $class, string $message, array $response): array
    {
        return ['ok' => false, 'name' => null, 'uri' => null, 'state' => null, 'expires_at' => null, 'response' => $response, 'failure' => $class, 'error' => $message];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<array{mime: string, base64: string}>  $images
     * @param  array{aspect_ratio: string, resolution: string, duration?: string}  $output
     * @param  ?string  $task  the task to send; null sends no generation_config, so the prompt alone tells the model how to use the images
     * @param  ?array{mime: string, uri?: string, base64?: string}  $video  a video sent before the images: the uri of an ACTIVE Files API file, or its bytes as base64; null for a request of images alone
     * @return array<string, mixed>
     */
    private static function request(array $entry, array $images, string $prompt, array $output, ?string $task, ?array $video = null): array
    {
        return [
            'model' => (string) $entry['model'],
            'input' => [
                ...match (true) {
                    $video === null => [],
                    isset($video['uri']) => [['type' => 'video', 'uri' => (string) $video['uri'], 'mime_type' => (string) $video['mime']]],
                    default => [['type' => 'video', 'data' => (string) ($video['base64'] ?? ''), 'mime_type' => (string) $video['mime']]],
                },
                ...array_map(static fn (array $image): array => [
                    'type' => 'image',
                    'data' => $image['base64'],
                    'mime_type' => $image['mime'],
                ], $images),
                ['type' => 'text', 'text' => $prompt],
            ],
            'response_format' => [
                'type' => 'video',
                'aspect_ratio' => $output['aspect_ratio'],
                'resolution' => $output['resolution'],
                ...(isset($output['duration']) ? ['duration' => $output['duration']] : []),
                'delivery' => 'uri',
            ],
            ...($task === null ? [] : ['generation_config' => ['video_config' => ['task' => $task]]]),
            'background' => false,
            'store' => true,
        ];
    }

    /**
     * @param  array{max_long_edge: int, max_bytes: int, jpeg_quality: int, processor: string}  $policy  max_long_edge below 1 sets no limit on the size of the image; an image within max_bytes is then sent as it is
     * @return array{ok: bool, error: ?string, mime: ?string, base64: ?string, sent_sha256: ?string, sent_bytes: int,
     *               sent_width: ?int, sent_height: ?int, transform: array<string, mixed>}
     */
    public static function reference(string $bytes, string $mime, array $policy): array
    {
        $size = @getimagesizefromstring($bytes);

        if (! is_array($size) || $size[0] < 1 || $size[1] < 1) {
            return self::referenceFail('khong doc duoc kich thuoc anh');
        }

        if (($size['mime'] ?? null) !== $mime) {
            return self::referenceFail('MIME khai bao '.$mime.' khac dinh dang that '.($size['mime'] ?? 'khong ro'));
        }

        try {
            $source = @imagecreatefromstring($bytes);
        } catch (\Throwable) {
            $source = false;
        }

        if ($source === false) {
            return self::referenceFail('GD khong giai ma duoc anh '.$mime.' — du lieu anh hong');
        }

        [$width, $height] = $size;
        $longEdge = max($width, $height);
        $edgeLimit = $policy['max_long_edge'] < 1 ? $longEdge : $policy['max_long_edge'];

        if ($longEdge <= $edgeLimit && strlen($bytes) <= $policy['max_bytes']) {
            return self::referenceOk($bytes, $mime, $width, $height, ['type' => 'none', 'processor' => $policy['processor']]);
        }

        $scale = min(1, $edgeLimit / $longEdge);
        $toWidth = max(1, (int) round($width * $scale));
        $toHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($toWidth, $toHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $toWidth, $toHeight, $width, $height);
        ob_start();
        imagejpeg($canvas, null, $policy['jpeg_quality']);
        $jpeg = (string) ob_get_clean();

        if ($jpeg === '' || strlen($jpeg) > $policy['max_bytes']) {
            return self::referenceFail(sprintf('ban dan xuat %dx%d nang %d byte, vuot %d byte', $toWidth, $toHeight, strlen($jpeg), $policy['max_bytes']));
        }

        return self::referenceOk($jpeg, 'image/jpeg', $toWidth, $toHeight, [
            'type' => 'resize_jpeg',
            'processor' => $policy['processor'],
            'from' => [$width, $height],
            'to' => [$toWidth, $toHeight],
            'jpeg_quality' => $policy['jpeg_quality'],
            'crop' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, ambiguous: bool, job_id: ?string, request_id: ?string,
     *               response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string}
     */
    public function submit(array $entry, array $payload): array
    {
        if (trim($this->apiKey) === '') {
            return $this->submitFail(RenderFailureClass::AUTHENTICATION, 'GEMINI_API_KEY chua cau hinh.', []);
        }

        try {
            $response = $this->http
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->asJson()
                ->timeout($this->timeoutSeconds)
                ->post(sprintf('%s/%s/%s', rtrim($this->baseUrl, '/'), $entry['api_version'], VideoModelRegistry::INTERACTIONS), $payload);
        } catch (ConnectionException $e) {
            return $this->ambiguous('ket noi dut sau khi da gui: '.Str::limit($e->getMessage(), 200));
        }

        $body = self::scrub((array) $response->json());

        if ($response->failed()) {
            return $this->submitFail($this->classify($response), sprintf(
                'Omni %d: %s',
                $response->status(),
                Str::limit((string) ($response->json('error.message') ?? $response->body()), 300),
            ), $body);
        }

        $uri = $this->videoUriFrom((array) $response->json());
        $file = $uri === null || preg_match(self::FILE_PATTERN, $uri, $match) !== 1 ? null : 'files/'.$match[1];

        if ($file === null) {
            return $this->ambiguous(sprintf(
                'Omni tra 200 nhung khong co uri video hop le; video co the da duoc sinh va tinh phi — interaction %s giu trong response de doi soat, khong gui lai.',
                is_string($body['id'] ?? null) ? $body['id'] : '(khong co id)',
            ), $body);
        }

        return [
            'ok' => true,
            'ambiguous' => false,
            'job_id' => $file,
            'request_id' => $response->header('x-request-id') ?: null,
            'response' => $body,
            'failure' => null,
            'error' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{ok: bool, done: bool, video_uri: ?string, response: array<string, mixed>,
     *               failure: ?RenderFailureClass, error: ?string}
     */
    public function poll(array $entry, string $jobId): array
    {
        if (preg_match('#^files/[A-Za-z0-9_-]+$#', $jobId) !== 1) {
            return $this->pollFail(RenderFailureClass::INVALID_REQUEST, 'job id khong phai files/{id}: '.$jobId, [], true);
        }

        $base = sprintf('%s/%s/%s', rtrim($this->baseUrl, '/'), $entry['api_version'], $jobId);

        try {
            $response = $this->http
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->timeout($this->pollTimeoutSeconds)
                ->retry(2, 1000, when: static fn (Throwable $e): bool => $e instanceof RequestException
                    && $e->response->status() === 429, throw: false)
                ->get($base);
        } catch (ConnectionException $e) {
            return $this->pollFail(RenderFailureClass::TRANSIENT_NETWORK,
                'khong noi duoc de poll: '.Str::limit($e->getMessage(), 200), [], false);
        }

        $body = self::scrub((array) $response->json());

        if ($response->failed()) {
            return $this->pollFail($this->classify($response), sprintf(
                'Omni file %d: %s',
                $response->status(),
                Str::limit((string) ($response->json('error.message') ?? $response->body()), 300),
            ), $body, false);
        }

        return match ($body['state'] ?? null) {
            'ACTIVE' => ['ok' => true, 'done' => true, 'video_uri' => $base.':download?alt=media',
                'response' => $body, 'failure' => null, 'error' => null],
            'FAILED' => $this->pollFail(RenderFailureClass::PROVIDER_5XX,
                'file Omni FAILED: '.Str::limit((string) json_encode($body['error'] ?? null), 300), $body, true),
            default => ['ok' => true, 'done' => false, 'video_uri' => null,
                'response' => $body, 'failure' => null, 'error' => null],
        };
    }

    /**
     * @return array{ok: bool, sha256: ?string, bytes: int, mime: ?string, local_path: ?string,
     *               failure: ?RenderFailureClass, error: ?string}
     */
    public function download(string $uri, string $path): array
    {
        return $this->files->download($uri, $path);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    public static function scrub(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::scrub($item);
            } elseif ($key === 'data' && is_string($item) && strlen($item) > self::SCRUB_FROM_CHARS) {
                $value[$key] = '[base64 omitted: '.strlen($item).' chars]';
            }
        }

        return $value;
    }

    /** @param array<mixed> $body */
    private function videoUriFrom(array $body): ?string
    {
        $found = null;
        $walk = function (mixed $node) use (&$walk, &$found): void {
            if ($found !== null || ! is_array($node)) {
                return;
            }

            if (($node['type'] ?? null) === 'video' && is_string($node['uri'] ?? null)) {
                $found = $node['uri'];

                return;
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };

        foreach (is_array($body['steps'] ?? null) ? $body['steps'] : [] as $step) {
            if (is_array($step) && ($step['type'] ?? null) === self::OUTPUT_STEP) {
                $walk($step);
            }
        }

        return $found !== null && $this->trusted($found) ? $found : null;
    }

    private function trusted(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower((string) ($parts['host'] ?? '')), $this->downloadHosts, true);
    }

    /**
     * @param  array<string, mixed>  $transform
     * @return array{ok: bool, error: ?string, mime: ?string, base64: ?string, sent_sha256: ?string, sent_bytes: int,
     *               sent_width: ?int, sent_height: ?int, transform: array<string, mixed>}
     */
    private static function referenceOk(string $bytes, string $mime, int $width, int $height, array $transform): array
    {
        return ['ok' => true, 'error' => null, 'mime' => $mime, 'base64' => base64_encode($bytes),
            'sent_sha256' => hash('sha256', $bytes), 'sent_bytes' => strlen($bytes),
            'sent_width' => $width, 'sent_height' => $height, 'transform' => $transform];
    }

    /**
     * @return array{ok: bool, error: ?string, mime: ?string, base64: ?string, sent_sha256: ?string, sent_bytes: int,
     *               sent_width: ?int, sent_height: ?int, transform: array<string, mixed>}
     */
    private static function referenceFail(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'mime' => null, 'base64' => null, 'sent_sha256' => null, 'sent_bytes' => 0,
            'sent_width' => null, 'sent_height' => null, 'transform' => []];
    }

    private function classify(Response $response): RenderFailureClass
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
        return ['ok' => false, 'ambiguous' => false, 'job_id' => null, 'request_id' => null,
            'response' => $response, 'failure' => $class, 'error' => $message];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{ok: bool, ambiguous: bool, job_id: ?string, request_id: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string}
     */
    private function ambiguous(string $message, array $response = []): array
    {
        return ['ok' => false, 'ambiguous' => true, 'job_id' => null, 'request_id' => null,
            'response' => $response, 'failure' => RenderFailureClass::AMBIGUOUS_PROVIDER_OUTCOME, 'error' => $message];
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{ok: bool, done: bool, video_uri: ?string, response: array<string, mixed>, failure: ?RenderFailureClass, error: ?string}
     */
    private function pollFail(RenderFailureClass $class, string $message, array $response, bool $done): array
    {
        return ['ok' => false, 'done' => $done, 'video_uri' => null, 'response' => $response,
            'failure' => $class, 'error' => $message];
    }
}
