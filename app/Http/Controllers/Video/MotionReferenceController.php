<?php

namespace App\Http\Controllers\Video;

use App\Services\Video\MotionReferenceScreenService;
use App\Services\Video\Video3DTaskSupport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page of the screen "Tham chiếu 3D" (route video-projects.motion-reference): the summary and the timeline of every shot, the
 * block "Mô hình Moto 3D", the block of the whole timeline and the block of each shot. The page comes with the state of every shot
 * and of the 3D model; a block reads its state again from its own controller (Video3DModelController, Video3DTimelineController,
 * Video3DShotController) only after one of its actions or when the summary says it changed, and the block of the whole timeline when
 * it is opened. This page reads only.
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
     * 2. asksForOverviewOnly(): the page script asks only for the summary parts, which it draws again after an action and while a
     *    run goes on — MotionReferenceScreenService::screen() and overviewResponse();
     * 3. else the whole page with everything it shows read in one request — MotionReferenceScreenService::page(): the summary, the
     *    block of every shot, the block "Mô hình Moto 3D" and the block of the whole timeline — so choosing a shot or opening a block
     *    reads nothing more (screenPageResponse()).
     * Reading writes nothing, calls no model and renders nothing.
     *
     * @param  MotionReferenceScreenService  $motionReferenceScreenService  reads what the screen shows
     * @return Response the whole page, or only its summary parts when the page script asks for them
     */
    public function screen(Request $request, MotionReferenceScreenService $motionReferenceScreenService, string $id): Response
    {
        $this->open($id);

        if ($this->asksForOverviewOnly($request)) {
            $screen = $motionReferenceScreenService->screen($id);

            return $this->overviewResponse($this->screenData($id, $screen));
        }

        $page = $motionReferenceScreenService->page($id);
        $pageData = $this->screenData($id, $page['screen']) + ['shotBlocks' => $page['shot_blocks'], 'modelBlock' => $page['model_block'], 'timelineBlock' => $page['timeline_block']];

        return $this->screenPageResponse($pageData);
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
     * @param  array<string, mixed>  $screenData  screenData(), with shotBlocks (the block of every shot, by shot id), modelBlock and timelineBlock
     * @return Response the whole page with the layout of the admin (chrome())
     */
    private function screenPageResponse(array $screenData): Response
    {
        return response()->view('video-projects.motion-reference', $this->chrome() + $screenData);
    }
}
