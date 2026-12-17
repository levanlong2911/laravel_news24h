<?php

namespace App\Form;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LocationForm
{
    private const REQUEST_ID = 'regex:/^(P|BG)[0-9]{2}$/';

    private const LOCATION = 'regex:/^LOC[0-9]{2,}$/';

    /** @var array<string, list<string>> what every act on the floor plans of a set names: the set the page showed, the version it was drawn at and the click */
    private const LAYOUT = [
        'stage_id' => ['required', 'uuid'],
        'content_hash' => ['required', 'string', 'max:80'],
        'prompts_hash' => ['required', 'string', 'max:80'],
        'expected_version' => ['required', 'integer', 'min:0'],
        'operation_id' => ['required', 'uuid'],
    ];

    public function requestedStage(Request $request): ?string
    {
        $stage = $request->query('stage');

        return is_string($stage) && Str::isUuid($stage) ? $stage : null;
    }

    /** @return array<string, mixed> */
    public function write(Request $request): array
    {
        return Validator::make($request->all(), [
            'operation_id' => ['required', 'uuid'],
            'effort' => ['nullable', 'string', Rule::in((array) config('video.superyacht.locations.efforts'))],
        ], ['operation_id.*' => 'Thiếu mã thao tác — tải lại trang.', 'effort.*' => 'Mức effort không hợp lệ.'])->validate();
    }

    /** @return array<string, mixed> the render of a background, or the retry of one of its cells when it names image_id */
    public function render(Request $request): array
    {
        return Validator::make($request->all(), [
            'request_id' => ['required', self::REQUEST_ID],
            'image_id' => ['nullable', 'uuid'],
            'stage_id' => ['required_without:image_id', 'nullable', 'uuid'],
            'content_hash' => ['required_without:image_id', 'nullable', 'string', 'max:80'],
            'prompts_hash' => ['required_without:image_id', 'nullable', 'string', 'max:80'],
            'prompt_sha256' => ['required_without:image_id', 'nullable', 'string', 'max:80'],
            'source_hash' => ['required_without:image_id', 'nullable', 'string', 'max:80'],
            'selection_version' => ['required_without:image_id', 'nullable', 'integer', 'min:0'],
            'environment_hash' => ['nullable', 'string', 'max:80'],
            'provider_model' => ['nullable', 'string', 'max:120'],
            'quality' => ['nullable', 'string', 'max:20'],
            'size' => ['nullable', 'string', 'max:20'],
            'aspect_ratio' => ['nullable', 'string', 'max:10'],
            'image_size' => ['nullable', 'string', 'max:10'],
            'variations' => ['nullable', 'integer', 'min:1'],
            'guide' => ['nullable', 'boolean'],
            'operation_id' => ['required', 'uuid'],
        ], ['*' => 'Thiết lập render không hợp lệ — tải lại trang.'])->validate();
    }

    /** @return array<string, mixed> the image chosen for a background, with what the page showed for it: expected_artifact_id is sent empty while the background has no image in use */
    public function choose(Request $request): array
    {
        return Validator::make($request->all(), [
            'request_id' => ['required', self::REQUEST_ID],
            'artifact_id' => ['required', 'uuid'],
            'stage_id' => ['required', 'uuid'],
            'content_hash' => ['required', 'string', 'max:80'],
            'expected_artifact_id' => ['present', 'nullable', 'uuid'],
            'expected_source_hash' => ['required', 'string', 'max:80'],
        ], ['*' => 'Thiếu dữ liệu chọn ảnh — tải lại trang.'])->validate();
    }

    /** @return array<string, mixed> */
    public function standard(Request $request): array
    {
        return Validator::make($request->all(), [
            'location' => ['required', 'regex:/^LOC[0-9]{2}$/'],
            'plate' => ['required', 'regex:/^BG[0-9]{2}$/'],
            'stage_id' => ['required', 'uuid'],
            'content_hash' => ['required', 'string', 'max:80'],
            'prompts_hash' => ['required', 'string', 'max:80'],
            'selection_version' => ['required', 'integer', 'min:0'],
            'environment_hash' => ['nullable', 'string', 'max:80'],
            'operation_id' => ['required', 'uuid'],
        ], ['*' => 'Thiếu dữ liệu chọn ảnh chuẩn — tải lại trang.'])->validate();
    }

    /** @return array<string, mixed> the places to build from the floor plan of the set the page showed */
    public function build(Request $request): array
    {
        return Validator::make($request->all(), self::LAYOUT + [
            'locations' => ['required', 'array', 'min:1', 'max:99'],
            'locations.*' => ['required', 'string', self::LOCATION],
        ], ['*' => 'Thiếu dữ liệu dựng mặt bằng — tải lại trang.'])->validate();
    }

    /** @return array<string, mixed> the set the page showed with the environment it showed for every place, approved together */
    public function approveLayout(Request $request): array
    {
        $data = Validator::make($request->all(), self::LAYOUT + [
            'environment_hash' => ['required', 'string', 'max:80'],
            'environments' => ['required', 'array', 'min:1', 'max:99'],
            'environments.*.id' => ['required', 'uuid'],
            'environments.*.manifest_sha256' => ['required', 'string', 'max:80'],
        ], ['*' => 'Thiếu dữ liệu duyệt mặt bằng — tải lại trang.'])->validate();

        return ['environments' => array_map(static fn (array $row): array => ['id' => $row['id'], 'manifest_sha256' => $row['manifest_sha256']], $data['environments'])] + $data;
    }
}
