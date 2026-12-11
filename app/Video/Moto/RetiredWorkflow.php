<?php

declare(strict_types=1);

namespace App\Video\Moto;

use App\Models\VideoProject;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Tách quyền chạy khỏi quyền đọc: chỉ dự án mà chủ đề bài viết ánh xạ sang workflow moto (MotoContract::WORKFLOW, theo
 * video.superyacht.contracts.categories) còn được tạo hay chạy lượt mới. Dự án của workflow đã gỡ (yacht superyacht_v6_3,
 * chủ đề không ánh xạ, không chủ đề) chỉ còn xem lịch sử: dữ liệu, ghim và lượt đã lưu giữ nguyên, không tự nâng cấp.
 * Chặn ở lớp chuẩn bị thực thi — input builder của từng phase, request ghi (RefuseRetiredWorkflow) và worker (job) — nên một
 * lượt đã xếp hàng trước khi gỡ cũng không gọi model hay provider.
 */
final class RetiredWorkflow
{
    /** @return string the workflow the category of the project's article maps to, '' when it maps to none */
    public static function of(?VideoProject $project): string
    {
        $slug = $project?->article?->category?->slug;

        return is_string($slug) ? (string) (config('video.superyacht.contracts.categories')[$slug] ?? '') : '';
    }

    /** @return string the workflow of the project with that id, read without loading the model ('' when the project, its article or its category maps to none) */
    public static function ofId(string $projectId): string
    {
        $slug = DB::table('video_projects as p')
            ->join('articles as a', 'a.id', '=', 'p.article_id')
            ->join('categories as c', 'c.id', '=', 'a.category_id')
            ->where('p.id', $projectId)
            ->value('c.slug');

        return is_string($slug) ? (string) (config('video.superyacht.contracts.categories')[$slug] ?? '') : '';
    }

    public static function message(string $workflow): string
    {
        return 'Dự án thuộc luồng đã gỡ (workflow '.($workflow === '' ? 'không cấu hình' : $workflow).') — chỉ xem lịch sử; không tạo hay chạy lượt mới, không gọi model.';
    }

    /**
     * @return string the workflow of the project, which is the moto one
     *
     * @throws RuntimeException when the project belongs to a retired workflow: nothing is prepared, no model is called
     */
    public static function refuse(?VideoProject $project): string
    {
        $workflow = self::of($project);

        if (! MotoContract::is($workflow)) {
            throw new RuntimeException(self::message($workflow));
        }

        return $workflow;
    }

    /** @return ?string why a run of the project with that id may not start, null when it runs the moto workflow */
    public static function problemOf(string $projectId): ?string
    {
        $workflow = self::ofId($projectId);

        return MotoContract::is($workflow) ? null : self::message($workflow);
    }
}
