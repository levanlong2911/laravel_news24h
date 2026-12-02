<?php

namespace App\Http\Controllers;

use App\Form\AiJsonSchemaForm;
use App\Models\AiJsonSchema;
use App\Services\Admin\AiJsonSchemaService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * JSON schema các phase video. Bản nháp sửa và xoá được; bản đã phát hành giữ nguyên, muốn đổi thì tạo version mới
 * từ nó (add?from=id). Bản nháp đang được prompt liên kết hoặc schema khác tham chiếu ($ref) cũng giữ lại. Màn này
 * không phát hành.
 */
class AiJsonSchemaController extends Controller
{
    public function __construct(
        private AiJsonSchemaService $aiJsonSchemaService,
        private AiJsonSchemaForm $form,
    ) {}

    public function index(Request $request)
    {
        // 1. Kiểm tra và lấy điều kiện lọc.
        $filters = $this->form->filters($request);

        // 2. Lấy danh sách schema và các ID trên trang hiện tại.
        $schemaList = $this->aiJsonSchemaService->getAll($filters);
        $schemaIds = $schemaList->pluck('id');

        // 3. Chuẩn bị dữ liệu cho màn hình danh sách.
        $pageData = [
            'list' => $schemaList,
            'ids' => $schemaIds,
            'filters' => $filters,
        ];

        $viewData = $this->viewData($pageData);

        // 4. Hiển thị danh sách schema.
        return view('ai-json-schema.index', $viewData);
    }

    public function add(Request $request)
    {
        // 1. Chuẩn bị dữ liệu khi mở màn hình tạo schema.
        if (! $request->isMethod('post')) {
            // ?from=id: dùng nội dung schema có sẵn làm điểm bắt đầu cho version mới.
            $sourceId = $request->query('from');
            $sourceSchema = null;

            if (is_string($sourceId) && Str::isUuid($sourceId)) {
                $sourceSchema = $this->aiJsonSchemaService->getById($sourceId);
            }

            $pageData = [
                'source' => $sourceSchema,
            ];

            $viewData = $this->viewData($pageData);

            return view('ai-json-schema.add', $viewData);
        }

        // 2. Kiểm tra dữ liệu gửi lên trước khi tạo bản nháp.
        $validated = $this->form->validate($request);

        // 3. Xác định người tạo và gọi service lưu schema nháp.
        try {
            $actor = $this->actor();
            $schema = $this->aiJsonSchemaService->createDraft($validated, $actor);
        } catch (RuntimeException $e) {
            $errorMessage = $e->getMessage();

            return redirect()
                ->back()
                ->withInput()
                ->with('error', $errorMessage);
        }

        // 4. Chuyển tới schema vừa tạo và thông báo kết quả.
        $successMessage = "Đã tạo {$schema->namespace}/{$schema->schema_key}@{$schema->version} (bản nháp) — chưa phát hành.";

        return redirect()
            ->route('ai-json-schema.detail', $schema->id)
            ->with('success', $successMessage);
    }

    public function detail(string $id)
    {
        // 1. Tìm schema cần hiển thị.
        $schema = $this->aiJsonSchemaService->getById($id);

        if (! $schema) {
            // To the list, never back(): the page before may be this same missing one, a redirect to itself.
            return redirect()
                ->route('ai-json-schema.index')
                ->with('error', 'Không tìm thấy schema.');
        }

        // 2. Chuẩn bị dữ liệu cho màn hình chi tiết.
        $pageData = [
            'schema' => $schema,
        ];

        $viewData = $this->viewData($pageData);

        // 3. Hiển thị nội dung và thông tin schema.
        return view('ai-json-schema.detail', $viewData);
    }

    public function update(Request $request, string $id)
    {
        // 1. Tìm schema cần chỉnh sửa.
        $schema = $this->aiJsonSchemaService->getById($id);

        if (! $schema) {
            // To the list, never back(): the page before may be this same missing one, a redirect to itself.
            return redirect()
                ->route('ai-json-schema.index')
                ->with('error', 'Không tìm thấy schema.');
        }

        // 2. Giữ nguyên schema đã phát hành, chỉ cho chỉnh sửa bản nháp.
        if ($schema->status === AiJsonSchema::PUBLISHED) {
            return redirect()
                ->route('ai-json-schema.detail', $schema->id)
                ->with('info', 'Schema đã phát hành không sửa được — tạo version mới từ nó.');
        }

        // 3. Chuẩn bị dữ liệu khi mở màn hình chỉnh sửa.
        if (! $request->isMethod('post')) {
            $pageData = [
                'schema' => $schema,
            ];

            $viewData = $this->viewData($pageData);

            return view('ai-json-schema.update', $viewData);
        }

        // 4. Kiểm tra dữ liệu gửi lên cho schema đang chỉnh sửa.
        $validated = $this->form->validate($request, $id);

        // 5. Gọi service cập nhật bản nháp.
        try {
            $schema = $this->aiJsonSchemaService->updateDraft($id, $validated);
        } catch (RuntimeException $e) {
            $errorMessage = $e->getMessage();

            return redirect()
                ->back()
                ->withInput()
                ->with('error', $errorMessage);
        }

        // 6. Chuyển tới schema vừa lưu và thông báo kết quả.
        $successMessage = "Đã lưu bản nháp {$schema->namespace}/{$schema->schema_key}@{$schema->version}.";

        return redirect()
            ->route('ai-json-schema.detail', $schema->id)
            ->with('success', $successMessage);
    }

    public function delete(Request $request)
    {
        // 1. Kiểm tra danh sách ID được chọn.
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'uuid',
        ]);

        $selectedIds = (array) $request->input('ids');
        $ids = array_filter($selectedIds);

        if (empty($ids)) {
            return redirect()
                ->back()
                ->with('info', 'Không có schema nào được chọn.');
        }

        // 2. Gọi service xóa các bản nháp đủ điều kiện; DB từ chối thì transaction đã hoàn tác, không xoá gì.
        try {
            $result = $this->aiJsonSchemaService->deleteDraftsByIds($ids);
        } catch (RuntimeException $e) {
            return redirect()
                ->route('ai-json-schema.index')
                ->with('error', $e->getMessage());
        }

        // 3. Chuẩn bị thông báo số bản nháp đã xóa.
        $message = 'Không có schema nào được xoá';

        if ($result['deleted'] > 0) {
            $message = "{$result['deleted']} bản nháp đã xoá";
        }

        // 4. Liệt kê từng lý do giữ lại schema.
        $keptReasons = [];

        if ($result['published'] > 0) {
            $keptReasons[] = "{$result['published']} schema đã phát hành";
        }

        if ($result['linked'] > 0) {
            $keptReasons[] = "{$result['linked']} schema đang được prompt liên kết";
        }

        if ($result['referenced'] > 0) {
            $keptReasons[] = $result['referenced'].' schema đang được schema khác tham chiếu ($ref)';
        }

        if ($keptReasons !== []) {
            $keptMessage = implode(', ', $keptReasons);
            $message .= '; giữ lại '.$keptMessage;
        }

        // 5. Bổ sung số schema không còn tồn tại.
        if ($result['missing'] > 0) {
            $message .= "; {$result['missing']} schema không còn tồn tại";
        }

        // 6. Trở về danh sách và hiển thị kết quả.
        return redirect()
            ->route('ai-json-schema.index')
            ->with('success', $message);
    }

    /** Người tạo ghi vào schema: tên admin (cột 100 ký tự). */
    private function actor(): string
    {
        $user = auth()->user();
        $actorName = $user?->name;

        if ($actorName === null) {
            $actorName = auth()->id();
        }

        if ($actorName === null) {
            $actorName = 'admin';
        }

        // Giới hạn theo độ dài cột created_by.
        return Str::limit((string) $actorName, 100, '');
    }

    private function viewData(array $extra = []): array
    {
        $defaultData = [
            'route' => 'ai-json-schema',
            'action' => 'admin-ai-json-schema',
            'menu' => 'menu-open',
            'active' => 'active',
        ];

        $viewData = array_merge($defaultData, $extra);

        return $viewData;
    }
}
