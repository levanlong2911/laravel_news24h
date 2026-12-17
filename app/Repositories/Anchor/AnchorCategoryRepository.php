<?php

declare(strict_types=1);

namespace App\Repositories\Anchor;

use App\Models\Article;
use App\Models\Category;
use App\Repositories\Anchor\Concerns\ReadsAnchorContext;
use App\Repositories\Eloquent\CategoryRepository;
use App\Services\Video\Anchor\AnchorReadContext;

final class AnchorCategoryRepository extends CategoryRepository
{
    use ReadsAnchorContext;

    private const AREA = 'categories';

    public function __construct(private readonly AnchorReadContext $anchor)
    {
        parent::__construct();
    }

    public function findCategory(?string $categoryId): ?Category
    {
        $category = $this->anchor->project()->article?->category;

        return $category !== null && $categoryId !== null && (string) $category->id === $categoryId
            ? $category
            : $this->fallback(__FUNCTION__, (string) $categoryId, func_get_args());
    }

    public function findCategoryOfArticle(Article $article): ?Category
    {
        return $article->category;
    }
}
