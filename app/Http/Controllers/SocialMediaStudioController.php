<?php

namespace App\Http\Controllers;

use App\Http\Services\AwsUploadService;
use App\Http\Services\MetaOAuthService;
use App\Http\Services\SocialMediaStudioService;
use App\Http\Services\SystemUserMetaService;
use App\Models\SocialMediaAccount;
use App\Models\SocialOauthSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SocialMediaStudioController extends Controller
{
    public function __construct(
        private readonly SocialMediaStudioService $service,
        private readonly MetaOAuthService $metaOAuthService,
    ) {
    }

    public function index(Request $request)
    {
        $posts = $this->service->listPosts($request->only(['status', 'format', 'search', 'per_page', 'sort']));

        return response()->json([
            'success' => true,
            'data' => $posts,
        ]);
    }

    public function show(int $id)
    {
        $post = $this->service->getPost($id);

        return response()->json([
            'success' => true,
            'data' => $post,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->service->draftValidationRules(false));
        $post = $this->service->createDraft($request->user(), $validated);

        return response()->json([
            'success' => true,
            'message' => 'Social post draft created.',
            'data' => $post,
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $validated = $request->validate($this->service->draftValidationRules(true));
        $post = $this->service->updateDraft($request->user(), $id, $validated);

        return response()->json([
            'success' => true,
            'message' => 'Social post draft updated.',
            'data' => $post,
        ]);
    }

    public function submitForApproval(Request $request, int $id)
    {
        $post = $this->service->submitForApproval($request->user(), $id);

        return response()->json([
            'success' => true,
            'message' => 'Social post submitted for approval.',
            'data' => $post,
        ]);
    }

    public function approve(Request $request, int $id)
    {
        $post = $this->service->approvePost($request->user(), $id);

        return response()->json([
            'success' => true,
            'message' => 'Social post approved.',
            'data' => $post,
        ]);
    }

    public function reject(Request $request, int $id)
    {
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $post = $this->service->rejectPost($request->user(), $id, $validated['rejection_reason']);

        return response()->json([
            'success' => true,
            'message' => 'Social post rejected.',
            'data' => $post,
        ]);
    }

    public function schedule(Request $request, int $id)
    {
        $validated = $request->validate([
            'scheduled_at' => ['required', 'string', 'max:64'],
            'scheduled_timezone' => ['sometimes', 'string', 'max:64'],
            'target_account_ids' => ['required', 'array', 'min:1'],
            'target_account_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $post = $this->service->schedulePost($request->user(), $id, $validated);

        return response()->json([
            'success' => true,
            'message' => 'Social post scheduled.',
            'data' => $post,
        ]);
    }

    public function reschedule(Request $request, int $id)
    {
        $validated = $request->validate([
            'scheduled_at' => ['required', 'string', 'max:64'],
            'scheduled_timezone' => ['sometimes', 'string', 'max:64'],
            'target_account_ids' => ['sometimes', 'array', 'min:1'],
            'target_account_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $post = $this->service->reschedulePost($request->user(), $id, $validated);

        return response()->json([
            'success' => true,
            'message' => 'Social post rescheduled.',
            'data' => $post,
        ]);
    }

    public function cancel(Request $request, int $id)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $post = $this->service->cancelPost($request->user(), $id, $validated['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Social post cancelled.',
            'data' => $post,
        ]);
    }

    public function retryPublication(Request $request, int $id, int $publicationId)
    {
        $post = $this->service->retryPublication($request->user(), $id, $publicationId);

        return response()->json([
            'success' => true,
            'message' => 'Publication queued for retry.',
            'data' => $post,
        ]);
    }

    public function reconcilePublication(Request $request, int $id, int $publicationId)
    {
        $post = $this->service->reconcilePublication($request->user(), $id, $publicationId);

        return response()->json([
            'success' => true,
            'message' => 'Publication reconciled.',
            'data' => $post,
        ]);
    }

    public function templates(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->listTemplates($request->boolean('include_inactive')),
        ]);
    }

    public function showTemplate(int $id)
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->getTemplate($id),
        ]);
    }

    public function storeTemplate(Request $request)
    {
        $validated = $request->validate($this->service->templateValidationRules());
        $template = $this->service->createTemplate($validated);

        return response()->json([
            'success' => true,
            'message' => 'Social media template created.',
            'data' => $template,
        ], 201);
    }

    public function updateTemplate(Request $request, int $id)
    {
        $validated = $request->validate($this->service->templateValidationRules($id));
        $template = $this->service->updateTemplate($id, $validated);

        return response()->json([
            'success' => true,
            'message' => 'Social media template updated.',
            'data' => $template,
        ]);
    }

    public function toggleTemplate(int $id)
    {
        $template = $this->service->toggleTemplate($id);

        return response()->json([
            'success' => true,
            'message' => $template->is_active ? 'Template activated.' : 'Template deactivated.',
            'data' => $template,
        ]);
    }

    public function questionFilters()
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->getQuestionFilters(),
        ]);
    }

    public function questions(Request $request)
    {
        $questions = $this->service->listQuestions($request->only([
            'curriculum_board_id',
            'class_id',
            'subject_id',
            'book_id',
            'unit_id',
            'topic_id',
            'slo_topic_id',
            'question_presentation_type_id',
            'difficulty',
            'language',
            'scenario_group_id',
            'search',
            'per_page',
            'page',
        ]));

        return response()->json([
            'success' => true,
            'data' => $questions,
        ]);
    }

    public function showQuestion(int $id)
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->getQuestionDetail($id),
        ]);
    }

    public function presignMedia(Request $request, AwsUploadService $awsUploadService)
    {
        $validated = $request->validate([
            'fileName' => ['required', 'string', 'max:255'],
            'contentType' => ['required', 'string', 'in:image/jpeg,image/png'],
            'size' => ['required', 'integer', 'min:100', 'max:10485760'],
            'purpose' => ['sometimes', 'string', 'in:post,template'],
        ]);

        $purpose = $validated['purpose'] ?? 'post';
        $contentType = $validated['contentType'];
        if ($purpose === 'post' && $contentType !== 'image/jpeg') {
            return response()->json([
                'success' => false,
                'message' => 'Only JPEG (.jpg/.jpeg) files are supported for social media slide exports.',
            ], 422);
        }

        $extension = strtolower(pathinfo($validated['fileName'], PATHINFO_EXTENSION));
        $allowedExt = $contentType === 'image/png' ? ['png'] : ['jpg', 'jpeg'];
        if (!in_array($extension, $allowedExt, true)) {
            return response()->json([
                'success' => false,
                'message' => 'File extension does not match contentType.',
            ], 422);
        }

        $safeBase = Str::slug(pathinfo($validated['fileName'], PATHINFO_FILENAME) ?: 'social-slide');
        $generatedName = $safeBase . '-' . Str::random(10);
        $baseDir = $purpose === 'template' ? 'social-media/templates/' : 'social-media/posts/';
        $directory = $baseDir . date('Y') . '/' . date('m');
        $uploadExt = $contentType === 'image/png' ? 'png' : 'jpg';

        $upload = $awsUploadService->getPresignedUploadUrl(
            $uploadExt,
            $directory,
            $generatedName,
            5,
            ['ContentType' => $contentType]
        );

        if (!$upload || empty($upload['public_url'])) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate presigned upload URL.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'key' => $upload['key'],
            'uploadUrl' => $upload['upload_url'],
            'cdnUrl' => $upload['public_url'],
            'headers' => $upload['headers'] ?? [],
            'expiresAt' => $upload['expires_at'] ?? null,
        ]);
    }

    public function imageProxy(Request $request)
    {
        $validated = $request->validate([
            'url' => ['required', 'url', 'max:2000'],
        ]);

        $targetUrl = $validated['url'];
        $parsed = parse_url($targetUrl);
        if (($parsed['scheme'] ?? '') !== 'https' || empty($parsed['host']) || !empty($parsed['user']) || !empty($parsed['pass'])) {
            return response()->json(['message' => 'Only plain HTTPS URLs are allowed.'], 422);
        }

        $host = strtolower($parsed['host']);
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0', '169.254.169.254'], true) || filter_var($host, FILTER_VALIDATE_IP)) {
            return response()->json(['message' => 'Direct IP or localhost URLs are not permitted.'], 403);
        }

        $allowedHosts = array_filter([
            parse_url((string) config('filesystems.cdn_url'), PHP_URL_HOST),
            parse_url((string) config('filesystems.disks.s3.url'), PHP_URL_HOST),
            config('filesystems.disks.s3.bucket')
                ? config('filesystems.disks.s3.bucket') . '.s3.' . config('filesystems.disks.s3.region') . '.amazonaws.com'
                : null,
            config('filesystems.disks.s3.bucket')
                ? config('filesystems.disks.s3.bucket') . '.s3.amazonaws.com'
                : null,
        ]);

        if (!in_array($host, array_map('strtolower', $allowedHosts), true)) {
            return response()->json(['message' => 'Image host is not permitted for studio proxy.'], 403);
        }

        // Prevent DNS rebinding / private IP resolution
        $resolvedIps = @gethostbynamel($host);
        if (is_array($resolvedIps)) {
            foreach ($resolvedIps as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return response()->json(['message' => 'Resolved host IP is not permitted.'], 403);
                }
            }
        }

        $response = Http::withoutRedirecting()->timeout(10)->get($targetUrl);
        if ($response->status() >= 300 && $response->status() < 400) {
            return response()->json(['message' => 'Redirects are not permitted for studio image proxy.'], 422);
        }
        if (!$response->successful()) {
            return response()->json(['message' => 'Unable to fetch image from origin.'], 502);
        }

        $body = $response->body();
        if (strlen($body) > 10 * 1024 * 1024) {
            return response()->json(['message' => 'Image exceeds maximum allowed size (10 MB).'], 422);
        }

        $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        $allowedMimeTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif'];
        if (!in_array($contentType, $allowedMimeTypes, true)) {
            return response()->json(['message' => 'Target resource is not a supported raster image.'], 422);
        }

        return response($body, 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($body),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    public function accounts()
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->listAccounts(),
            'meta_config' => $this->metaOAuthService->configStatus(),
        ]);
    }

    public function syncSystemUser(Request $request, SystemUserMetaService $systemUserService)
    {
        try {
            $result = $systemUserService->syncAccounts($request->user());

            return response()->json([
                'success' => true,
                'message' => 'System User Facebook Page and Instagram Business assets synced and verified.',
                'data' => $result['accounts'],
                'granted_scopes' => $result['granted_scopes'],
                'verified_at' => $result['verified_at'],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first() ?: 'System User configuration is incomplete.',
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function startMetaOAuth(Request $request)
    {
        $validated = $request->validate([
            'platform_scope' => ['sometimes', 'string', Rule::in(SocialOauthSession::SCOPES)],
        ]);

        $payload = $this->metaOAuthService->startOAuth(
            $request->user(),
            $validated['platform_scope'] ?? SocialOauthSession::SCOPE_ALL
        );

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    public function handleMetaOAuthCallback(Request $request)
    {
        $frontendUrl = rtrim((string) config('services.meta.frontend_url', 'http://localhost:4100'), '/');
        $targetBase = "{$frontendUrl}/social-studio/accounts";

        try {
            $session = $this->metaOAuthService->handleCallback(
                $request->user(),
                $request->only(['code', 'state', 'error', 'error_reason', 'error_description'])
            );

            return redirect()->away("{$targetBase}?oauth_session={$session->id}");
        } catch (AuthorizationException $e) {
            return redirect()->away($targetBase . '?oauth_error=' . urlencode($e->getMessage()));
        } catch (\Throwable $e) {
            return redirect()->away($targetBase . '?oauth_error=' . urlencode($e->getMessage()));
        }
    }

    public function getMetaOAuthSession(Request $request, int $sessionId)
    {
        try {
            $data = $this->metaOAuthService->getSanitizedSession($request->user(), $sessionId);

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function connectMetaAccounts(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer', 'min:1'],
            'account_keys' => ['required', 'array', 'min:1'],
            'account_keys.*' => ['required', 'string', 'max:120'],
        ]);

        try {
            $accounts = $this->metaOAuthService->connectAccounts(
                $request->user(),
                (int) $validated['session_id'],
                $validated['account_keys']
            );

            return response()->json([
                'success' => true,
                'data' => $accounts,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function verifyAccount(int $id)
    {
        $account = SocialMediaAccount::findOrFail($id);
        $updated = $this->metaOAuthService->verifyAccount($account);

        return response()->json([
            'success' => true,
            'data' => $updated,
        ]);
    }

    public function disconnectAccount(int $id)
    {
        $account = SocialMediaAccount::findOrFail($id);
        $updated = $this->metaOAuthService->disconnectAccount($account);

        return response()->json([
            'success' => true,
            'data' => $updated,
        ]);
    }
}
