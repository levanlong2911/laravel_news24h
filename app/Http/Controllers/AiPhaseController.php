<?php

namespace App\Http\Controllers;

use App\Form\AiPhaseForm;
use App\Services\Admin\AiPhaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Prompt các phase video theo chủ đề. Mỗi lần lưu là một revision nháp mới (revision đã ghi không sửa, không xoá),
 * nên màn này không có xoá. Màn này không phát hành: bản nháp không lượt chạy nào chọn.
 */
class AiPhaseController extends Controller
{
    public function __construct(
        private AiPhaseService $aiPhaseService,
        private AiPhaseForm $form,
    ) {}

    public function index(Request $request)
    {
        // 1. Kiểm tra và lấy điều kiện lọc.
        $filters = $this->form->filters($request);

        // 2. Lấy danh sách phase theo điều kiện lọc.
        $phaseList = $this->aiPhaseService->getAll($filters);

        // 3. Lấy các chủ đề hỗ trợ workflow.
        $topics = $this->aiPhaseService->topics();

        // 4. Chuẩn bị dữ liệu cho màn hình.
        $pageData = [
            'list' => $phaseList,
            'topics' => $topics,
            'filters' => $filters,
        ];

        $viewData = $this->viewData($pageData);

        // 5. Hiển thị màn hình danh sách phase.
        return view('ai-phase.index', $viewData);
    }

    public function add(Request $request)
    {
        // 1. Chuẩn bị dữ liệu khi mở màn hình tạo phase.
        if (! $request->isMethod('post')) {
            $topics = $this->aiPhaseService->topics();
            $schemas = $this->aiPhaseService->publishedSchemas();

            $pageData = [
                'topics' => $topics,
                'schemas' => $schemas,
            ];

            $viewData = $this->viewData($pageData);

            return view('ai-phase.add', $viewData);
        }

        // 2. Kiểm tra dữ liệu gửi lên; Laravel trả về form nếu validation không đạt.
        $validated = $this->form->validate($request, true);

        // 3. Xác định người tạo và gọi service tạo bản nháp đầu tiên.
        try {
            $actor = $this->actor();
            $draft = $this->aiPhaseService->create($validated, $actor);
        } catch (RuntimeException $e) {
            $errorMessage = $e->getMessage();

            return redirect()
                ->back()
                ->withInput()
                ->with('error', $errorMessage);
        }

        // 4. Chuyển tới bản nháp vừa tạo và thông báo kết quả.
        $successMessage = "Đã tạo {$draft->phase_code} revision {$draft->revision} (bản nháp) — chưa phát hành, chưa lượt chạy nào dùng.";

        return redirect()
            ->route('ai-phase.detail', $draft->id)
            ->with('success', $successMessage);
    }

    public function detail(string $id)
    {
        // 1. Tìm revision cần hiển thị.
        $phase = $this->aiPhaseService->getById($id);

        if (! $phase) {
            // To the list, never back(): the page before may be this same missing one, a redirect to itself.
            return redirect()
                ->route('ai-phase.index')
                ->with('error', 'Không tìm thấy revision prompt.');
        }

        // 2. Lấy lịch sử revision của phase.
        $history = $this->aiPhaseService->history($phase);

        // 3. Chuẩn bị dữ liệu cho màn hình chi tiết.
        $pageData = [
            'phase' => $phase,
            'history' => $history,
        ];

        $viewData = $this->viewData($pageData);

        // 4. Hiển thị revision và lịch sử.
        return view('ai-phase.detail', $viewData);
    }

    /**
     * "Lưu revision mới": revision được mở là gốc; nội dung và liên kết gửi lên thành một revision nháp mới của phase đó.
     * Revision gốc giữ nguyên.
     */
    public function update(Request $request, string $id)
    {
        // 1. Tìm revision gốc để tạo bản nháp mới từ nó.
        $phase = $this->aiPhaseService->getById($id);

        if (! $phase) {
            // To the list, never back(): the page before may be this same missing one, a redirect to itself.
            return redirect()
                ->route('ai-phase.index')
                ->with('error', 'Không tìm thấy revision prompt.');
        }

        // 2. Chuẩn bị dữ liệu khi mở màn hình chỉnh sửa.
        if (! $request->isMethod('post')) {
            $schemas = $this->aiPhaseService->publishedSchemas();

            $pageData = [
                'phase' => $phase,
                'schemas' => $schemas,
            ];

            $viewData = $this->viewData($pageData);

            return view('ai-phase.update', $viewData);
        }

        // 3. Kiểm tra nội dung và liên kết schema gửi lên.
        $validated = $this->form->validate($request, false);

        // 4. Lưu thành revision nháp mới, giữ nguyên revision gốc.
        try {
            $actor = $this->actor();
            $draft = $this->aiPhaseService->saveRevision($phase, $validated, $actor);
        } catch (RuntimeException $e) {
            $errorMessage = $e->getMessage();

            return redirect()
                ->back()
                ->withInput()
                ->with('error', $errorMessage);
        }

        // 5. Chuyển tới revision vừa lưu và thông báo kết quả.
        $successMessage = "Đã lưu revision {$draft->revision} (bản nháp) từ revision {$phase->revision} — chưa phát hành, chưa lượt chạy nào dùng.";

        return redirect()
            ->route('ai-phase.detail', $draft->id)
            ->with('success', $successMessage);
    }

    /** Người tạo ghi vào revision: tên admin (cột 100 ký tự). */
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
            'route' => 'ai-phase',
            'action' => 'admin-ai-phase',
            'menu' => 'menu-open',
            'active' => 'active',
        ];

        $viewData = array_merge($defaultData, $extra);

        return $viewData;
    }
}
