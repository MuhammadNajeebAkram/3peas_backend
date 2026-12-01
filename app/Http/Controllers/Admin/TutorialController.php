<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tutorial;
use App\Models\TutorialCategory;
use App\Support\YouTubeUrlHelper;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TutorialController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
            'tutorial_category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'language' => ['sometimes', 'nullable', Rule::in(Tutorial::SUPPORTED_LANGUAGES)],
            'is_published' => ['sometimes', 'nullable'],
            'is_featured' => ['sometimes', 'nullable'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Tutorial::with('category:id,name,slug,is_active')->ordered();

        if (! empty($data['search'])) {
            $search = '%'.trim((string) $data['search']).'%';
            $query->where(function ($sub) use ($search) {
                $sub->where('title', 'like', $search)
                    ->orWhere('short_description', 'like', $search);
            });
        }

        if (! empty($data['tutorial_category_id'])) {
            $query->where('tutorial_category_id', (int) $data['tutorial_category_id']);
        }

        if (! empty($data['language'])) {
            $query->where('language', $data['language']);
        }

        if (array_key_exists('is_published', $data) && $data['is_published'] !== null && $data['is_published'] !== '') {
            $query->where('is_published', filter_var($data['is_published'], FILTER_VALIDATE_BOOLEAN));
        }

        if (array_key_exists('is_featured', $data) && $data['is_featured'] !== null && $data['is_featured'] !== '') {
            $query->where('is_featured', filter_var($data['is_featured'], FILTER_VALIDATE_BOOLEAN));
        }

        $tutorials = $query->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            'success' => 1,
            'data' => $tutorials,
        ]);
    }

    public function show(int $id)
    {
        $tutorial = Tutorial::with('category:id,name,slug,is_active')->findOrFail($id);

        return response()->json([
            'success' => 1,
            'data' => $tutorial,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateTutorialPayload($request);

        $isPublished = (bool) ($validated['is_published'] ?? false);
        if ($isPublished && ! $this->userCanPublish($request)) {
            abort(403, 'You do not have permission to publish tutorials.');
        }

        $tutorial = Tutorial::create([
            'tutorial_category_id' => $validated['tutorial_category_id'],
            'title' => trim($validated['title']),
            'short_description' => isset($validated['short_description']) ? trim((string) $validated['short_description']) : null,
            'youtube_url' => $validated['canonical_youtube_url'],
            'youtube_video_id' => $validated['youtube_video_id'],
            'custom_thumbnail_url' => $validated['custom_thumbnail_url'] ?? null,
            'language' => $validated['language'],
            'duration' => isset($validated['duration']) ? trim((string) $validated['duration']) : null,
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'is_published' => $isPublished,
            'display_order' => (int) ($validated['display_order'] ?? 0),
            'published_at' => $isPublished ? now() : null,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => 1,
            'message' => 'Tutorial created.',
            'data' => $tutorial->load('category:id,name,slug,is_active'),
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $tutorial = Tutorial::findOrFail($id);
        $validated = $this->validateTutorialPayload($request, $tutorial);

        $nextPublished = array_key_exists('is_published', $validated)
            ? (bool) $validated['is_published']
            : $tutorial->is_published;

        if ($nextPublished !== $tutorial->is_published && ! $this->userCanPublish($request)) {
            abort(403, 'You do not have permission to change tutorial publication status.');
        }

        $publishedAt = $tutorial->published_at;
        if ($nextPublished && ! $tutorial->is_published) {
            $publishedAt = now();
        } elseif (! $nextPublished) {
            $publishedAt = null;
        }

        $tutorial->update([
            'tutorial_category_id' => $validated['tutorial_category_id'],
            'title' => trim($validated['title']),
            'short_description' => array_key_exists('short_description', $validated)
                ? ($validated['short_description'] !== null ? trim((string) $validated['short_description']) : null)
                : $tutorial->short_description,
            'youtube_url' => $validated['canonical_youtube_url'],
            'youtube_video_id' => $validated['youtube_video_id'],
            'custom_thumbnail_url' => array_key_exists('custom_thumbnail_url', $validated)
                ? $validated['custom_thumbnail_url']
                : $tutorial->custom_thumbnail_url,
            'language' => $validated['language'],
            'duration' => array_key_exists('duration', $validated)
                ? ($validated['duration'] !== null ? trim((string) $validated['duration']) : null)
                : $tutorial->duration,
            'is_featured' => array_key_exists('is_featured', $validated)
                ? (bool) $validated['is_featured']
                : $tutorial->is_featured,
            'is_published' => $nextPublished,
            'display_order' => array_key_exists('display_order', $validated)
                ? (int) $validated['display_order']
                : $tutorial->display_order,
            'published_at' => $publishedAt,
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => 1,
            'message' => 'Tutorial updated.',
            'data' => $tutorial->fresh()->load('category:id,name,slug,is_active'),
        ]);
    }

    public function togglePublish(Request $request, int $id)
    {
        $tutorial = Tutorial::findOrFail($id);
        $data = $request->validate([
            'is_published' => ['required', 'boolean'],
        ]);

        $isPublished = (bool) $data['is_published'];
        $tutorial->update([
            'is_published' => $isPublished,
            'published_at' => $isPublished ? ($tutorial->published_at ?? now()) : null,
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => 1,
            'message' => $isPublished ? 'Tutorial published.' : 'Tutorial unpublished.',
            'data' => $tutorial->fresh()->load('category:id,name,slug,is_active'),
        ]);
    }

    public function toggleFeatured(Request $request, int $id)
    {
        $tutorial = Tutorial::findOrFail($id);
        $data = $request->validate([
            'is_featured' => ['required', 'boolean'],
        ]);

        $tutorial->update([
            'is_featured' => (bool) $data['is_featured'],
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => 1,
            'message' => $tutorial->is_featured ? 'Tutorial marked as featured.' : 'Tutorial removed from featured.',
            'data' => $tutorial->fresh()->load('category:id,name,slug,is_active'),
        ]);
    }

    public function updateOrder(Request $request, int $id)
    {
        $tutorial = Tutorial::findOrFail($id);
        $data = $request->validate([
            'display_order' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        $tutorial->update([
            'display_order' => (int) $data['display_order'],
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'success' => 1,
            'message' => 'Tutorial display order updated.',
            'data' => $tutorial->fresh()->load('category:id,name,slug,is_active'),
        ]);
    }

    public function destroy(int $id)
    {
        $tutorial = Tutorial::findOrFail($id);
        $tutorial->delete();

        return response()->json([
            'success' => 1,
            'message' => 'Tutorial deleted.',
        ]);
    }

    /**
     * Public-facing read-only endpoint for future LMS consumption.
     * Strictly exposes ONLY published tutorials in active categories.
     */
    public function publicIndex(Request $request)
    {
        $data = $request->validate([
            'category' => ['sometimes', 'nullable', 'string', 'max:140'],
            'language' => ['sometimes', 'nullable', Rule::in(Tutorial::SUPPORTED_LANGUAGES)],
            'featured' => ['sometimes', 'nullable'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = Tutorial::query()
            ->select([
                'id',
                'tutorial_category_id',
                'title',
                'short_description',
                'youtube_url',
                'youtube_video_id',
                'custom_thumbnail_url',
                'language',
                'duration',
                'is_featured',
                'display_order',
                'published_at',
            ])
            ->published()
            ->whereHas('category', fn ($q) => $q->where('is_active', true))
            ->with('category:id,name,slug,display_order')
            ->orderByDesc('is_featured')
            ->orderBy('display_order')
            ->orderByDesc('id');

        if (! empty($data['category'])) {
            $slugOrId = $data['category'];
            $query->whereHas('category', function ($q) use ($slugOrId) {
                if (is_numeric($slugOrId)) {
                    $q->where('id', (int) $slugOrId);
                } else {
                    $q->where('slug', $slugOrId);
                }
            });
        }

        if (! empty($data['language'])) {
            $query->where('language', $data['language']);
        }

        if (array_key_exists('featured', $data) && $data['featured'] !== null && $data['featured'] !== '') {
            $query->where('is_featured', filter_var($data['featured'], FILTER_VALIDATE_BOOLEAN));
        }

        return response()->json([
            'success' => 1,
            'data' => $query->paginate((int) ($data['per_page'] ?? 20)),
        ]);
    }

    private function validateTutorialPayload(Request $request, ?Tutorial $existing = null): array
    {
        $data = $request->validate([
            'tutorial_category_id' => ['required', 'integer', 'exists:tutorial_categories,id'],
            'title' => ['required', 'string', 'max:200'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'youtube_url' => ['required_without:youtube_video_id', 'nullable', 'string', 'max:500'],
            'youtube_video_id' => ['required_without:youtube_url', 'nullable', 'string', 'max:500'],
            'custom_thumbnail_url' => ['nullable', 'string', 'max:500'],
            'language' => ['required', Rule::in(Tutorial::SUPPORTED_LANGUAGES)],
            'duration' => ['nullable', 'string', 'max:32'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_published' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        // Ensure category is active (unless keeping an already-assigned inactive category on update)
        $category = TutorialCategory::findOrFail((int) $data['tutorial_category_id']);
        if (! $category->is_active && (! $existing || (int) $existing->tutorial_category_id !== (int) $category->id)) {
            throw ValidationException::withMessages([
                'tutorial_category_id' => 'Please select an active tutorial category.',
            ]);
        }

        $rawYouTube = $data['youtube_url'] ?? $data['youtube_video_id'] ?? null;
        $videoId = YouTubeUrlHelper::extractVideoId($rawYouTube);
        if ($videoId === null) {
            throw ValidationException::withMessages([
                'youtube_url' => 'Enter a valid YouTube video URL or 11-character YouTube video ID.',
            ]);
        }

        $customThumb = isset($data['custom_thumbnail_url']) ? trim((string) $data['custom_thumbnail_url']) : null;
        if ($customThumb === '') {
            $customThumb = null;
        }
        if ($customThumb !== null) {
            if (
                ! filter_var($customThumb, FILTER_VALIDATE_URL)
                || strtolower((string) parse_url($customThumb, PHP_URL_SCHEME)) !== 'https'
                || preg_match('/\.svg(?:\?|$)/i', $customThumb)
            ) {
                throw ValidationException::withMessages([
                    'custom_thumbnail_url' => 'Custom thumbnail must be a valid HTTPS raster image URL (PNG, JPEG, WebP, or GIF).',
                ]);
            }
        }

        $data['youtube_video_id'] = $videoId;
        $data['canonical_youtube_url'] = YouTubeUrlHelper::canonicalWatchUrl($videoId);
        $data['custom_thumbnail_url'] = $customThumb;

        return $data;
    }

    private function userCanPublish(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        $user->loadMissing('role.permissions');
        $roleName = str_replace(['-', ' '], '_', strtolower(trim((string) $user->role?->name)));
        if ($roleName === 'super_admin') {
            return true;
        }

        return $user->role?->permissions?->contains('name', 'tutorials.publish') ?? false;
    }
}
