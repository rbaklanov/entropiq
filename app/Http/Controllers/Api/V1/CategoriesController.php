<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\CategoryServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCategoryRequest;
use App\Http\Requests\UpdateCategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CategoriesController extends Controller
{
    public function __construct(
        private readonly CategoryServiceInterface $categoryService,
        private readonly SubscriptionServiceInterface $subscriptionService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return CategoryResource::collection(
            Category::forPicker($this->currentUser($request)->id, $request->string('type')->toString() ?: null),
        );
    }

    public function store(StoreCategoryRequest $request): JsonResponse
    {
        if (! $this->subscriptionService->canCreateCategory($this->currentUser($request))) {
            return response()->json([
                'message' => __('categories.limit_reached'),
                'upgrade_url' => route('settings.subscription'),
            ], 403);
        }

        $category = $this->categoryService->create($this->currentUser($request), $this->payload($request));

        return (new CategoryResource($category))->response()->setStatusCode(201);
    }

    public function update(UpdateCategoryRequest $request, Category $category): CategoryResource
    {
        return new CategoryResource(
            $this->categoryService->update($category, $this->payload($request)),
        );
    }

    public function destroy(Request $request, Category $category): JsonResponse
    {
        $this->ensureOwn($request, $category);

        $parentName = $category->parent?->localizedName() ?? '';
        $this->categoryService->delete($category);

        return response()->json(['message' => __('categories.deleted', ['parent' => $parentName])]);
    }

    /** @return array{name: string, parent_id: int, icon: string} */
    private function payload(StoreCategoryRequest|UpdateCategoryRequest $request): array
    {
        return [
            'name' => $request->string('name')->toString(),
            'parent_id' => $request->integer('parent_id'),
            'icon' => $request->string('icon')->toString(),
        ];
    }

    private function ensureOwn(Request $request, Category $category): void
    {
        abort_if($category->is_system || $category->user_id !== $this->currentUser($request)->id, 403);
    }
}
