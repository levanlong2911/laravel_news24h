<?php

namespace App\Http\Controllers\Video;

use App\Services\Video\MotionReferenceScreenService;
use App\Services\Video\Video3DTaskSupport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page of the screen "Tham chiếu 3D" (route video-projects.motion-reference): the list of the shots, one frame for the shot
 * shown, the block "Mô hình Moto 3D" and the block of the whole timeline. The page comes with the list alone; its script reads the
 * shot shown, the 3D model and the whole timeline from their own controllers (Video3DShotController, Video3DModelController,
 * Video3DTimelineController) when they are shown. This page reads only.
 * Every action receives the services it uses as its own parameters (method injection), so a request builds only those.
 */
final class MotionReferenceController extends Video3DController
{
    /** @var string the request header the page script of the screen sends to read only its summary parts again */
    private const OVERVIEW_REQUEST_HEADER = 'X-Mref-Part';

    /** @var string the value of OVERVIEW_REQUEST_HEADER that asks for the summary parts */
    private const OVERVIEW_PART = 'overview';

    /** @var string the answer header that tells the page script the answer is the summary parts it asked for */
    private const OVERVIEW_ANSWER_HEADER = 'X-Mref-Fragment';

    /**
     * The screen "Tham chiếu 3D", in three steps:
     * 1. open(): the 3D module is switched on and the project belongs to the person, else 404;
     * 2. MotionReferenceScreenService::screen(): the list of the shots, read by one query;
     * 3. asksForOverviewOnly(): the page script asks only for the summary parts, which it draws again after an action and while a
     *    run goes on (overviewResponse()); else the whole page (screenPageResponse()).
     * Reading writes nothing, calls no model and renders nothing.
     *
     * @param  MotionReferenceScreenService  $motionReferenceScreenService  reads the list
     * @return Response the whole page, or only its summary parts when the page script asks for them
     */
    public function screen(Request $request, MotionReferenceScreenService $motionReferenceScreenService, string $id): Response
    {
        $this->open($id);

        $screenData = $this->screenData($id, $motionReferenceScreenService->screen($id));

        return $this->asksForOverviewOnly($request) ? $this->overviewResponse($screenData) : $this->screenPageResponse($screenData);
    }

    /**
     * @param  array<string, mixed>  $screen  MotionReferenceScreenService::screen()
     * @return array{id: string, screen: array<string, mixed>, offline: ?string, flashId: string} what the page and its summary parts
     * are drawn from: the project id, the summary, why the 3D module cannot run on this machine (null when it can) and the id of the
     * notice part (FLASH)
     */
    private function screenData(string $id, array $screen): array
    {
        return [
            'id' => $id,
            'screen' => $screen,
            'offline' => Video3DTaskSupport::offline(),
            'flashId' => self::FLASH,
        ];
    }

    /** @return bool whether the page script asks only for the summary parts (header OVERVIEW_REQUEST_HEADER: OVERVIEW_PART), which it draws again after an action and while a run goes on */
    private function asksForOverviewOnly(Request $request): bool
    {
        return $request->header(self::OVERVIEW_REQUEST_HEADER) === self::OVERVIEW_PART;
    }

    /**
     * @param  array<string, mixed>  $screenData  screenData()
     * @return Response the summary parts alone (head, strip and list of shots: the partial draws all three when part is null),
     * marked with OVERVIEW_ANSWER_HEADER so the page script tells them from a whole page such as the login page, and never kept by a cache
     */
    private function overviewResponse(array $screenData): Response
    {
        $html = view('video-projects.partials.motion-reference-overview', $screenData + ['part' => null])->render();

        return response($html)
            ->header(self::OVERVIEW_ANSWER_HEADER, '1')
            ->header('Cache-Control', self::NO_STORE);
    }

    /**
     * @param  array<string, mixed>  $screenData  screenData()
     * @return Response the whole page with the layout of the admin (chrome())
     */
    private function screenPageResponse(array $screenData): Response
    {
        return response()->view('video-projects.motion-reference', $this->chrome() + $screenData);
    }
}
