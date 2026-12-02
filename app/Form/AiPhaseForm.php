<?php

namespace App\Form;

use App\Models\AiJsonSchema;
use App\Models\AiPhase;
use App\Models\AiPhaseSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AiPhaseForm
{
    /**
     * Validate dữ liệu form prompt phase.
     *
     * Liên kết schema được soi bằng đúng các điều kiện PhaseRevisions áp khi ghi (vai trò, chế độ, slot, JSON Pointer)
     * nên form và lúc ghi không thể lệch nhau. Không nhận revision, hash, trạng thái, is_current hay người tạo từ form:
     * PhaseRevisions và server quản lý chúng.
     *
     * @param  bool  $new  bản nháp đầu của một phase chủ đề chưa có (hỏi chủ đề, mã, tên, thứ tự); false: revision mới của
     *                     một phase đã có (chỉ nội dung, liên kết và ghi chú)
     * @return array<string, mixed> có `links` khi form gửi danh sách liên kết (kể cả rỗng); không có `links`: giữ liên kết
     *                              của revision gốc
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function validate(Request $request, bool $new): array
    {
        $rules = [
            'prompt_content' => ['bail', 'required', 'string'],
            'change_note' => ['bail', 'required', 'string', 'max:2000'],
            // The edit form posts links_sent so that removing every link is told apart from keeping the links of the base.
            'links_sent' => ['nullable', 'boolean'],
            'links' => ['nullable', 'array'],
            'links.*.role' => ['bail', 'required', Rule::in(AiPhaseSchema::ROLES)],
            'links.*.slot_key' => ['bail', 'required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            // Whether each schema exists is asked once for every link, in the after hook below.
            'links.*.schema_id' => ['bail', 'required', 'uuid'],
            'links.*.data_pointer' => ['nullable', 'string', 'max:255'],
            'links.*.validation_mode' => ['bail', 'required', Rule::in(AiPhaseSchema::MODES)],
            'links.*.is_required' => ['nullable', 'boolean'],
        ];

        if ($new) {
            $rules += [
                'category_id' => ['bail', 'required', 'uuid', Rule::exists('categories', 'id')],
                'phase_code' => ['bail', 'required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9-]*$/'],
                'name' => ['bail', 'required', 'string', 'max:255'],
                'sort_order' => ['bail', 'required', 'integer', 'min:0', 'max:65535'],
            ];
        }

        $validator = Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($request) {
            $links = array_filter((array) $request->input('links', []), 'is_array');
            $seen = [];

            foreach ($links as $index => $link) {
                // A field sent as an array is already an error of its own rule; it is never cast to a string here.
                $pointer = $link['data_pointer'] ?? '';

                if (is_string($pointer) && ! AiPhaseSchema::isPointer($pointer)) {
                    $validator->errors()->add("links.{$index}.data_pointer", 'data_pointer phải để trống (cả câu trả lời) hoặc là JSON Pointer bắt đầu bằng "/" (dấu ~ chỉ đi với 0 hoặc 1).');
                }

                if (! is_string($link['role'] ?? null) || ! is_string($link['slot_key'] ?? null)) {
                    continue;
                }

                $key = $link['role'].'/'.$link['slot_key'];

                if (isset($seen[$key])) {
                    $validator->errors()->add("links.{$index}.slot_key", "Liên kết {$key} bị trùng — mỗi vai trò và slot chỉ một liên kết.");
                }

                $seen[$key] = true;
            }

            // One query for the schemas of every link, not one per link.
            $wanted = array_filter(array_map(static fn (array $link): mixed => $link['schema_id'] ?? null, $links), static fn (mixed $id): bool => is_string($id) && Str::isUuid($id));
            $found = $wanted === [] ? [] : array_flip(AiJsonSchema::query()->whereIn('id', array_values(array_unique($wanted)))->pluck('id')->map(static fn ($id): string => (string) $id)->all());

            foreach ($wanted as $index => $id) {
                if (! isset($found[$id])) {
                    $validator->errors()->add("links.{$index}.schema_id", 'Schema của liên kết không còn tồn tại — chọn lại schema.');
                }
            }
        });

        $validated = $validator->validate();

        if (($validated['links_sent'] ?? false) && ! isset($validated['links'])) {
            $validated['links'] = [];
        }

        unset($validated['links_sent']);

        return $validated;
    }

    /**
     * Validate bộ lọc danh sách: chủ đề là UUID, chuỗi có giới hạn, trạng thái đã biết — một tham số mảng (?q[]=x) hay
     * giá trị lạ là lỗi validation chứ không thành lỗi server.
     *
     * @return array{category_id?: ?string, phase_code?: ?string, status?: ?string, q?: ?string}
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function filters(Request $request): array
    {
        return Validator::make($request->query(), [
            'category_id' => ['nullable', 'uuid'],
            'phase_code' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in([AiPhase::DRAFT, AiPhase::PUBLISHED])],
            'q' => ['nullable', 'string', 'max:100'],
        ])->validate();
    }
}
