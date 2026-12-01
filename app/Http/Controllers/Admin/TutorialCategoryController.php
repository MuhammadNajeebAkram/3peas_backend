<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tutorial;
use App\Models\TutorialCategory;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TutorialCategoryController extends Controller
{
    public function index(Request $request)
    {
        $query = TutorialCategory::withCount('tutorials')->ordered();

        if ($request->filled('search')) {
            $search = '%'.trim((string) $request->input('search')).'%';
            $query->where(function ($sub) use ($search) {
                $sub->where('name', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        if ($request->filled('is_active') && $request->input('is_active') !== '') {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        return response()->json([
            'success' => 1,
            'data' => $query->get(),
        ]);
    }

    public function active()
    {
        $categories = TutorialCategory::active()
            ->ordered()
            ->get(['id', 'name', 'slug', 'description', 'display_order', 'is_active']);

        return response()->json([
            'success' => 1,
            'data' => $categories,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('tutorial_categories', 'name')],
            'description' => ['nullable', 'string', 'max:1000'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $slug = $this->uniqueSlug($data['name']);

        $category = TutorialCategory::create([
            'name' => trim($data['name']),
            'slug' => $slug,
            'description' => isset($data['description']) ? trim((string) $data['description']) : null,
            'display_order' => (int) ($data['display_order'] ?? 0),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => 1,
            'message' => 'Tutorial category created.',
            'data' => $category->loadCount('tutorials'),
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $category = TutorialCategory::findOrFail($id);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('tutorial_categories', 'name')->ignore($category->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $trimmedName = trim($data['name']);
        $updates = [
            'name' => $trimmedName,
            'description' => array_key_exists('description', $data)
                ? ($data['description'] !== null ? trim((string) $data['description']) : null)
                : $category->description,
            'display_order' => array_key_exists('display_order', $data)
                ? (int) $data['display_order']
                : $category->display_order,
            'is_active' => array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : $category->is_active,
            'updated_by' => $request->user()?->id,
        ];

        if ($trimmedName !== $category->name) {
            $updates['slug'] = $this->uniqueSlug($trimmedName, $category->id);
        }

        $category->update($updates);

        return response()->json([
            'success' => 1,
            'message' => 'Tutorial category updated.',
            'data' => $category->fresh()->loadCount('tutorials'),
        ]);
    }

    public function toggleStatus(Request $request, int $id)
    {
        $category = TutorialCategory::findOrFail($id);
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $category->update([
            'is_active' => (bool) $data['is_active'],
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => 1,
            'message' => $category->is_active ? 'Category activated.' : 'Category deactivated.',
            'data' => $category->fresh()->loadCount('tutorials'),
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $data = $request->validate([
            'reassign_to_category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $targetId = isset($data['reassign_to_category_id']) ? (int) $data['reassign_to_category_id'] : null;

        try {
            return DB::transaction(function () use ($request, $id, $targetId) {
                $category = TutorialCategory::lockForUpdate()->findOrFail($id);
                $tutorialsCount = Tutorial::where('tutorial_category_id', $category->id)
                    ->lockForUpdate()
                    ->count();

                if ($tutorialsCount > 0) {
                    if (! $targetId) {
                        return response()->json([
                            'success' => 0,
                            'message' => "Cannot delete category '{$category->name}' because {$tutorialsCount} tutorial(s) are assigned to it. Reassign them to another category first.",
                            'tutorials_count' => $tutorialsCount,
                        ], 409);
                    }

                    if ($targetId === (int) $category->id) {
                        return response()->json([
                            'success' => 0,
                            'message' => 'Reassignment target category must be different from the category being deleted.',
                        ], 422);
                    }

                    $target = TutorialCategory::lockForUpdate()->find($targetId);
                    if (! $target || ! $target->is_active) {
                        return response()->json([
                            'success' => 0,
                            'message' => 'Select an active target category for reassignment.',
                        ], 422);
                    }

                    Tutorial::where('tutorial_category_id', $category->id)
                        ->update([
                            'tutorial_category_id' => $target->id,
                            'updated_by' => $request->user()?->id,
                            'updated_at' => now(),
                        ]);

                    $category->delete();

                    return response()->json([
                        'success' => 1,
                        'message' => "Reassigned {$tutorialsCount} tutorial(s) to '{$target->name}' and deleted '{$category->name}'.",
                    ]);
                }

                $category->delete();

                return response()->json([
                    'success' => 1,
                    'message' => 'Tutorial category deleted.',
                ]);
            });
        } catch (QueryException $e) {
            return response()->json([
                'success' => 0,
                'message' => 'Cannot delete category because tutorials are currently assigned to it. Refresh and reassign them first.',
            ], 409);
        }
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;
        $suffix = 2;

        while (
            TutorialCategory::where('slug', $slug)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
