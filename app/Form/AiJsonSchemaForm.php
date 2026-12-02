<?php

namespace App\Form;

use App\Models\AiJsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AiJsonSchemaForm
{
    /** The length of ai_json_schemas.json_schema_id and json_schema_dialect, which keep the $id and $schema a schema declares. */
    private const DECLARED_MAX = 255;

    /**
     * Validate dữ liệu form JSON schema.
     *
     * Ở bước này chỉ kiểm định danh, version và việc nội dung là một JSON object. Dialect, $id, compile, dependency và
     * fixture là cổng phát hành, dùng chung với lệnh phát hành, nên chưa kiểm ở form bản nháp. Không nhận hash, trạng
     * thái hay người tạo từ form.
     *
     * @param  ?string  $id  schema nháp đang sửa (bỏ qua chính nó khi kiểm trùng và đòi hash lúc mở trang); null: tạo mới
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validate(Request $request, ?string $id = null): array
    {
        $rules = [
            'namespace' => ['bail', 'required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_-]*$/'],
            'schema_key' => ['bail', 'required', 'string', 'max:64', 'regex:/^[A-Za-z][A-Za-z0-9_.-]*$/'],
            'version' => [
                'bail', 'required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+$/',
                // One version of a key in a namespace, as the unique index of the table holds it.
                Rule::unique('ai_json_schemas', 'version')
                    ->where(fn ($query) => $query->where('namespace', $request->input('namespace'))->where('schema_key', $request->input('schema_key')))
                    ->ignore($id),
            ],
            'name' => ['bail', 'required', 'string', 'max:255'],
            'schema_content' => ['bail', 'required', 'string'],
            'change_note' => ['bail', 'required', 'string', 'max:2000'],
        ];

        if ($id !== null) {
            // AiJsonSchema::draftStamp() of the draft when the form was opened: a save over a draft someone saved since,
            // whichever of its fields that save changed, is refused.
            $rules['expected_stamp'] = ['bail', 'required', 'string', 'size:64'];
        }

        $validator = Validator::make($request->all(), $rules, [
            'version.regex' => 'version phải theo dạng MAJOR.MINOR.PATCH, ví dụ 1.2.0.',
            'version.unique' => 'Namespace và key này đã có version đó — chọn version khác.',
        ]);

        $validator->after(function ($validator) use ($request) {
            $content = $request->input('schema_content');

            if (! is_string($content) || $content === '') {
                return;
            }

            $decoded = json_decode($content);

            if (json_last_error() !== JSON_ERROR_NONE) {
                $validator->errors()->add('schema_content', 'Nội dung không phải JSON hợp lệ: '.json_last_error_msg().'.');
            } elseif (! is_object($decoded)) {
                $validator->errors()->add('schema_content', 'JSON Schema phải là một JSON object.');
            } else {
                // Storage, not meaning: the declared $id and $schema are kept in columns of DECLARED_MAX characters.
                foreach (['$id', '$schema'] as $key) {
                    $declared = $decoded->{$key} ?? null;

                    if (is_string($declared) && mb_strlen($declared) > self::DECLARED_MAX) {
                        $validator->errors()->add('schema_content', "\"{$key}\" dài ".mb_strlen($declared).' ký tự — tối đa '.self::DECLARED_MAX.' ký tự.');
                    }
                }
            }
        });

        return $validator->validate();
    }

    /**
     * Validate bộ lọc danh sách: chuỗi có giới hạn và trạng thái đã biết, nên một tham số mảng (?q[]=x) hay trạng thái
     * lạ là lỗi validation chứ không thành lỗi server.
     *
     * @return array{namespace?: ?string, status?: ?string, q?: ?string}
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function filters(Request $request): array
    {
        return Validator::make($request->query(), [
            'namespace' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in([AiJsonSchema::DRAFT, AiJsonSchema::PUBLISHED])],
            'q' => ['nullable', 'string', 'max:100'],
        ])->validate();
    }
}
