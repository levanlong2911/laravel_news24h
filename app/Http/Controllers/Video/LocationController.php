<?php

namespace App\Http\Controllers\Video;

use App\Form\AdminCustomValidator;
use App\Form\LocationForm;
use App\Services\Video\Location\LocationPageService;
use App\Services\Video\LocationReferenceService;
use App\Services\Video\LocationSourceService;
use App\Services\Video\LocationWriterService;
use App\Services\Video\ProjectOwnershipService;
use Illuminate\Http\Request;

final class LocationController extends VideoController
{
    public function __construct(
        AdminCustomValidator $form,
        ProjectOwnershipService $ownership,
        private readonly LocationForm $locationForm,
        private readonly LocationPageService $locationPageService,
    ) {
        parent::__construct($form, $ownership);
    }

    public function index(Request $request, string $id)
    {
        $project = $this->locationPageService->getProject($id, $this->actor());

        abort_if($project === null, 404);

        $this->authorizeProject($project);

        $page = $this->locationPageService->getPageData($project, $this->locationForm->requestedStage($request));

        return view('video-projects.locations', $this->chrome() + [
            'id' => $id,
            'step' => $page['step'],
            'scenesSupported' => $page['scenesSupported'],
        ]);
    }

    public function run(Request $request, string $id)
    {
        $this->ownedProject($id);

        $data = $this->locationForm->write($request);
        [$stage, $reason] = app(LocationWriterService::class)->run($id, (string) $data['operation_id'], isset($data['effort']) ? (string) $data['effort'] : null, $this->requester());

        if ($stage === null) {
            return back()->with('error', $reason);
        }

        if ($reason === 'queued') {
            return $this->queued($request, $id, $stage, 'tạo địa điểm và bối cảnh', route('video-projects.locations', $id));
        }

        return redirect()->route('video-projects.locations', ['id' => $id, 'stage' => $stage->id])->with('success', match ($reason) {
            'replayed' => 'Thao tác này đã chạy trước đó — không gọi model lần nữa.',
            default => 'Đã lưu địa điểm và bối cảnh — xem kết quả kiểm và prompt rồi render.',
        });
    }

    public function reset(string $id)
    {
        $this->ownedProject($id);

        [$done, $reason] = app(LocationWriterService::class)->reset($id);

        if (! $done) {
            return back()->with('error', $reason);
        }

        return back()->with('success', $reason === 'pending' ? self::CANCELLED : 'Đã reset lượt tạo địa điểm và bối cảnh bị kẹt.');
    }

    public function render(Request $request, string $id)
    {
        $this->ownedProject($id);

        $data = $this->locationForm->render($request);
        $service = app(LocationReferenceService::class);
        [$image, $reason] = isset($data['image_id'])
            ? $service->retry($id, (string) $data['image_id'], (string) $data['request_id'], (string) $data['operation_id'], $this->requester())
            : $service->render($id, (string) auth()->user()?->name, (string) $data['request_id'], $data, (string) $data['operation_id'], [
                'stage_id' => (string) $data['stage_id'],
                'content_hash' => (string) $data['content_hash'],
                'prompts_hash' => (string) $data['prompts_hash'],
                'prompt_sha256' => (string) $data['prompt_sha256'],
                'source_hash' => (string) $data['source_hash'],
                'selection_version' => (int) $data['selection_version'],
                'environment_hash' => $data['environment_hash'] ?? null,
            ], auth()->id(), $this->requester());

        return $image === null
            ? back()->with('error', $reason)
            : redirect()->to(route('video-projects.locations', $id).'#ref_'.$data['request_id'])->with('success', match ($reason) {
                'already_exists' => 'Ảnh với đúng thiết lập này đã có — không render lại.',
                'rendering' => "Lượt render {$data['request_id']} này đang chạy — không gửi lần nữa; trang tự cập nhật khi xong.",
                'queued' => "Đã đưa render {$data['request_id']} vào hàng đợi — chạy nền trên server; đóng trang vẫn chạy tiếp, trang tự cập nhật khi xong.",
                default => 'Render xong — duyệt ảnh cho bối cảnh này.',
            });
    }

    public function choose(Request $request, string $id)
    {
        $this->ownedProject($id);

        $data = $this->locationForm->choose($request);
        $actor = auth()->id();
        [$done, $reason] = app(LocationSourceService::class)->choose($id, (string) $data['request_id'], (string) $data['artifact_id'], [
            'stage_id' => (string) $data['stage_id'],
            'content_hash' => (string) $data['content_hash'],
            'artifact_id' => (string) $data['expected_artifact_id'],
            'source_hash' => (string) $data['expected_source_hash'],
        ], $actor === null ? null : (string) $actor);

        return $done
            ? redirect()->to(route('video-projects.locations', $id).'#ref_'.$data['request_id'])->with('success', $reason === 'unchanged'
                ? "Ảnh này đã là ảnh đang dùng của {$data['request_id']} — không đổi gì."
                : 'Đã duyệt ảnh cho '.$data['request_id'].'.')
            : back()->with('error', $reason);
    }

    /** @return \Illuminate\Http\RedirectResponse the text and the built environment of every place of it approved in one act, after which its images may be rendered; nothing is rendered here */
    public function approveLayout(Request $request, string $id)
    {
        $this->ownedProject($id);

        $data = $this->locationForm->approveLayout($request);
        [$done, $reason] = app(LocationSourceService::class)->approveLayout(
            $id,
            [
                'stage_id' => (string) $data['stage_id'],
                'content_hash' => (string) $data['content_hash'],
                'prompts_hash' => (string) $data['prompts_hash'],
                'environment_hash' => (string) $data['environment_hash'],
            ],
            (int) $data['expected_version'],
            $data['environments'],
            (string) $data['operation_id'],
            $this->actor(),
        );

        return $done
            ? redirect()->route('video-projects.locations', ['id' => $id, 'stage' => $data['stage_id']])->with('success', match ($reason) {
                'unchanged' => 'Bộ chữ và mặt bằng này đã là bộ đang dùng — không đổi gì.',
                'replayed' => 'Thao tác duyệt này đã xong trước đó — bộ đang dùng giữ nguyên.',
                default => 'Đã duyệt chữ và mặt bằng — giờ có thể render ảnh nền của bộ này.',
            })
            : back()->with('error', $reason);
    }

    /**
     * @return \Illuminate\Http\RedirectResponse the standard plate of a place chosen or changed. The request names the place, the plate and what the page showed — the set, its content hash, its prompt set and the selection version; the set on screen is put in use first when it is not, and nothing is written when any of them no longer holds. The role of a plate is never read from the request
     */
    public function standard(Request $request, string $id)
    {
        $this->ownedProject($id);

        $data = $this->locationForm->standard($request);
        $actor = auth()->id();
        [$done, $reason, $released] = app(LocationSourceService::class)->chooseStandard(
            $id,
            (string) $data['location'],
            (string) $data['plate'],
            (int) $data['selection_version'],
            $actor === null ? null : (string) $actor,
            ['stage_id' => (string) $data['stage_id'], 'content_hash' => (string) $data['content_hash'], 'prompts_hash' => (string) $data['prompts_hash'], 'environment_hash' => $data['environment_hash'] ?? null],
            (string) $data['operation_id'],
        );

        if (! $done) {
            return back()->with('error', $reason);
        }

        return redirect()->to(route('video-projects.locations', $id).'#ref_'.$data['plate'])->with('success', $reason === 'unchanged'
            ? "{$data['plate']} đã là ảnh chuẩn của {$data['location']} — không đổi gì."
            : "Đã chọn {$data['plate']} làm ảnh chuẩn của {$data['location']}.".($released === [] ? '' : ' Lựa chọn ảnh của '.implode(', ', $released).' đã được gỡ khỏi bộ đang dùng; ảnh, lượt render và chi phí vẫn giữ.'));
    }
}
