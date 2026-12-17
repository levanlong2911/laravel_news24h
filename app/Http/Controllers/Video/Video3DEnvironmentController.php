<?php

namespace App\Http\Controllers\Video;

use App\Form\LocationForm;
use App\Services\Video\Location\LocationEnvironmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The built environments of a Phase 5 set, shown by the tab "Bối cảnh" of the screen "Tạo Tài Sản 3D" (Video3DModelController::screen()):
 * - build(): the floor plans of the set built by code; no model is called and nothing is approved;
 * - show(): one built environment as the 3D viewer loads it.
 * Approving them is an act on the text of the set: LocationController::approveLayout().
 */
final class Video3DEnvironmentController extends Video3DController
{
    public function build(Request $request, LocationForm $locationForm, LocationEnvironmentService $locationEnvironmentService, string $id): RedirectResponse
    {
        $this->open($id);

        $data = $locationForm->build($request);
        [$done, $reason] = $locationEnvironmentService->build(
            $id,
            ['stage_id' => (string) $data['stage_id'], 'content_hash' => (string) $data['content_hash'], 'prompts_hash' => (string) $data['prompts_hash']],
            (int) $data['expected_version'],
            $data['locations'],
            (string) $data['operation_id'],
            $this->actor(),
        );

        return $done
            ? back()->with('success', $reason === 'reused'
                ? 'Mặt bằng không đổi — dùng lại bản dựng đã có, không tạo bản mới.'
                : 'Đã dựng mặt bằng 3D bằng code, không gọi AI — xem từng khung hình rồi bấm “Duyệt chữ và mặt bằng”.')
            : back()->with('error', $reason);
    }

    /** @return JsonResponse the set and the camera of every background of one built environment; not found when the project has none by that id or it is not whole */
    public function show(LocationEnvironmentService $locationEnvironmentService, string $id, string $environment): JsonResponse
    {
        $this->open($id);

        try {
            return response()->json($locationEnvironmentService->document($id, $environment), 200, ['Cache-Control' => self::NO_STORE], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (RuntimeException $e) {
            return $this->notFoundResponse($e->getMessage());
        }
    }
}
