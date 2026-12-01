<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Http\Middleware\CheckFrontendApiKey;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tutorial;
use App\Models\TutorialCategory;
use App\Models\User;
use App\Support\YouTubeUrlHelper;
use Database\Seeders\LmsPermissionsSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminTutorialManagementTest extends TestCase
{
    private const TUTORIALS = '/api/admin/auth/tutorials';

    private const CATEGORIES = '/api/admin/auth/tutorial-categories';

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'tutorial_test',
            'database.connections.tutorial_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('tutorial_test');

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_04_01_191541_create_permissions_table.php',
            '2026_04_01_191631_create_role_permissions_table.php',
            '2026_12_01_000001_create_tutorial_categories_table.php',
            '2026_12_01_000002_create_tutorials_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        $this->seed(LmsPermissionsSeeder::class);

        $this->withoutMiddleware([
            AttachJwtFromCookie::class,
            AuthenticateJwtCookieGuard::class,
            CheckFrontendApiKey::class,
        ]);

        $superRoleId = Role::where('name', 'super_admin')->value('id');
        $this->superAdmin = User::create(['name' => 'Super Admin', 'role_id' => $superRoleId]);
        $this->actingAs($this->superAdmin, 'api');
    }

    public function test_youtube_url_helper_extracts_valid_ids_and_rejects_invalid_urls(): void
    {
        $validInputs = [
            'dQw4w9WgXcQ',
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s',
            'https://youtu.be/dQw4w9WgXcQ?si=abc123',
            'https://www.youtube.com/embed/dQw4w9WgXcQ',
            'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
            'https://www.youtube.com/shorts/dQw4w9WgXcQ',
            'https://m.youtube.com/watch?v=dQw4w9WgXcQ',
        ];
        foreach ($validInputs as $input) {
            $this->assertSame('dQw4w9WgXcQ', YouTubeUrlHelper::extractVideoId($input), "Failed for {$input}");
        }

        $invalidInputs = [
            '',
            '   ',
            'short',
            'https://vimeo.com/123456789',
            'https://evil.example.com/watch?v=dQw4w9WgXcQ',
            'javascript:alert(1)',
            '<iframe src="https://youtube.com/embed/dQw4w9WgXcQ"></iframe>',
            'https://www.youtube.com/watch?v=invalid',
            'https://youtu.be/dQw4w9WgXcQ/extra',
            'https://www.youtube.com/embed/dQw4w9WgXcQ/extra',
            'https://www.youtube.com/shorts/dQw4w9WgXcQ/trailing/path',
            'https://www.youtube.com/watch/extra?v=dQw4w9WgXcQ',
        ];
        foreach ($invalidInputs as $input) {
            $this->assertNull(YouTubeUrlHelper::extractVideoId($input), "Should reject {$input}");
        }
    }

    public function test_category_crud_active_toggle_and_safe_delete_with_reassignment(): void
    {
        $catA = $this->postJson(self::CATEGORIES, [
            'name' => 'Getting Started',
            'description' => 'Onboarding guides',
            'display_order' => 1,
        ])->assertCreated()->json('data');

        $catB = $this->postJson(self::CATEGORIES, [
            'name' => 'Practice Tips',
            'display_order' => 2,
        ])->assertCreated()->json('data');

        $this->putJson(self::CATEGORIES.'/'.$catA['id'], [
            'name' => 'Getting Started Updated',
            'display_order' => 0,
        ])->assertOk()->assertJsonPath('data.name', 'Getting Started Updated');

        // Assign a tutorial to Category A
        $tut = $this->postJson(self::TUTORIALS, [
            'tutorial_category_id' => $catA['id'],
            'title' => 'Welcome to TST LMS',
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'language' => 'en',
        ])->assertCreated()->json('data');

        // Deleting in-use category without reassignment is blocked (409)
        $this->deleteJson(self::CATEGORIES.'/'.$catA['id'])
            ->assertConflict()
            ->assertJsonPath('tutorials_count', 1);

        // Safe reassignment & delete succeeds atomically
        $this->deleteJson(self::CATEGORIES.'/'.$catA['id'], [
            'reassign_to_category_id' => $catB['id'],
        ])->assertOk();

        $this->assertNull(TutorialCategory::find($catA['id']));
        $this->assertSame($catB['id'], Tutorial::find($tut['id'])->tutorial_category_id);

        // Deactivate Category B
        $this->patchJson(self::CATEGORIES.'/'.$catB['id'].'/status', ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->getJson(self::CATEGORIES.'/active')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_tutorial_crud_validation_publish_featured_ordering_filters_and_public_isolation(): void
    {
        $cat = TutorialCategory::create([
            'name' => 'Exam Prep',
            'slug' => 'exam-prep',
            'display_order' => 1,
            'is_active' => true,
        ]);

        // Reject invalid YouTube URL and insecure custom thumbnail
        $this->postJson(self::TUTORIALS, [
            'tutorial_category_id' => $cat->id,
            'title' => 'Bad Video',
            'youtube_url' => 'https://vimeo.com/123456',
            'language' => 'en',
        ])->assertUnprocessable()->assertJsonValidationErrors(['youtube_url']);

        $this->postJson(self::TUTORIALS, [
            'tutorial_category_id' => $cat->id,
            'title' => 'Bad Thumb',
            'youtube_url' => 'dQw4w9WgXcQ',
            'custom_thumbnail_url' => 'http://insecure.example.com/a.png',
            'language' => 'en',
        ])->assertUnprocessable()->assertJsonValidationErrors(['custom_thumbnail_url']);

        // Create unpublished tutorial
        $t1 = $this->postJson(self::TUTORIALS, [
            'tutorial_category_id' => $cat->id,
            'title' => 'How to Take MCQ Practice Tests',
            'short_description' => 'Step-by-step walkthrough.',
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ?t=10',
            'language' => 'en',
            'duration' => '04:30',
            'display_order' => 5,
            'is_published' => false,
        ])->assertCreated()
            ->assertJsonPath('data.youtube_video_id', 'dQw4w9WgXcQ')
            ->assertJsonPath('data.embed_url', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?rel=0')
            ->assertJsonPath('data.thumbnail_url', 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg')
            ->json('data');

        // Public API must NOT expose unpublished tutorial
        $this->getJson('/api/tutorials')->assertOk()->assertJsonPath('data.total', 0);

        // Publish without full edit, mark featured, and update display order
        $this->patchJson(self::TUTORIALS.'/'.$t1['id'].'/publish', ['is_published' => true])
            ->assertOk()
            ->assertJsonPath('data.is_published', true);
        $this->assertNotNull(Tutorial::find($t1['id'])->published_at);

        $this->patchJson(self::TUTORIALS.'/'.$t1['id'].'/featured', ['is_featured' => true])
            ->assertOk()
            ->assertJsonPath('data.is_featured', true);

        $this->patchJson(self::TUTORIALS.'/'.$t1['id'].'/order', ['display_order' => 1])
            ->assertOk()
            ->assertJsonPath('data.display_order', 1);

        // Public API now exposes published tutorial
        $this->getJson('/api/tutorials')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $t1['id']);

        // Create Urdu tutorial (unpublished) and verify filters + pagination
        $this->postJson(self::TUTORIALS, [
            'tutorial_category_id' => $cat->id,
            'title' => 'اردو گائیڈ',
            'youtube_url' => 'M7lc1UVf-VE',
            'language' => 'ur',
            'is_published' => false,
        ])->assertCreated();

        $this->getJson(self::TUTORIALS.'?search=MCQ&language=en&is_published=1&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        // Delete tutorial
        $this->deleteJson(self::TUTORIALS.'/'.$t1['id'])->assertOk();
        $this->assertNull(Tutorial::find($t1['id']));
    }

    public function test_permissions_restrict_unauthorized_admin_users(): void
    {
        $cat = TutorialCategory::create([
            'name' => 'General',
            'slug' => 'general',
            'is_active' => true,
        ]);

        $role = Role::create(['name' => 'content_viewer']);
        $user = User::create(['name' => 'Viewer', 'role_id' => $role->id]);
        $this->actingAs($user, 'api');

        $this->getJson(self::TUTORIALS)->assertForbidden();
        $this->getJson(self::CATEGORIES)->assertForbidden();

        // Grant only tutorials.view + tutorials.create (no publish or delete)
        $role->permissions()->sync(
            Permission::whereIn('name', ['tutorials.view', 'tutorials.create'])->pluck('id')
        );
        $this->actingAs($user->fresh(), 'api');

        $this->getJson(self::TUTORIALS)->assertOk();
        // Attempting to create directly as published without tutorials.publish -> 403
        $this->postJson(self::TUTORIALS, [
            'tutorial_category_id' => $cat->id,
            'title' => 'Unauthorized Publish',
            'youtube_url' => 'dQw4w9WgXcQ',
            'language' => 'en',
            'is_published' => true,
        ])->assertForbidden();

        // Creating as unpublished succeeds
        $created = $this->postJson(self::TUTORIALS, [
            'tutorial_category_id' => $cat->id,
            'title' => 'Draft Tutorial',
            'youtube_url' => 'dQw4w9WgXcQ',
            'language' => 'en',
        ])->assertCreated()->json('data');

        // Cannot publish or delete without respective permissions
        $this->patchJson(self::TUTORIALS.'/'.$created['id'].'/publish', ['is_published' => true])->assertForbidden();
        $this->deleteJson(self::TUTORIALS.'/'.$created['id'])->assertForbidden();

        // Grant tutorials.update (still without tutorials.publish) -> PUT attempting to publish must be rejected (403)
        $role->permissions()->sync(
            Permission::whereIn('name', ['tutorials.view', 'tutorials.create', 'tutorials.update'])->pluck('id')
        );
        $this->actingAs($user->fresh(), 'api');
        $this->putJson(self::TUTORIALS.'/'.$created['id'], [
            'tutorial_category_id' => $cat->id,
            'title' => 'Draft Tutorial Updated',
            'youtube_url' => 'dQw4w9WgXcQ',
            'language' => 'en',
            'is_published' => true,
        ])->assertForbidden();
        $this->assertFalse(Tutorial::find($created['id'])->is_published);
    }

    public function test_public_api_security_key_enforcement_inactive_category_exclusion_and_audit_field_minimization(): void
    {
        config(['services.frontend.api_key' => 'test-frontend-key']);

        $activeCat = TutorialCategory::create([
            'name' => 'Active Cat',
            'slug' => 'active-cat',
            'display_order' => 1,
            'is_active' => true,
        ]);
        $inactiveCat = TutorialCategory::create([
            'name' => 'Inactive Cat',
            'slug' => 'inactive-cat',
            'display_order' => 2,
            'is_active' => false,
        ]);

        Tutorial::create([
            'tutorial_category_id' => $activeCat->id,
            'title' => 'Visible Tutorial',
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'youtube_video_id' => 'dQw4w9WgXcQ',
            'language' => 'en',
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $this->superAdmin->id,
            'updated_by' => $this->superAdmin->id,
        ]);

        // Published tutorial in an INACTIVE category must be excluded
        Tutorial::create([
            'tutorial_category_id' => $inactiveCat->id,
            'title' => 'Hidden Inactive Category Tutorial',
            'youtube_url' => 'https://www.youtube.com/watch?v=M7lc1UVf-VE',
            'youtube_video_id' => 'M7lc1UVf-VE',
            'language' => 'en',
            'is_published' => true,
            'published_at' => now(),
            'created_by' => $this->superAdmin->id,
            'updated_by' => $this->superAdmin->id,
        ]);

        // Re-enable CheckFrontendApiKey middleware for this security assertion
        $this->withMiddleware([CheckFrontendApiKey::class]);

        // Missing or invalid x-frontend-api-key -> 401 Unauthorized
        $this->getJson('/api/tutorials')->assertUnauthorized();
        $this->withHeaders(['x-frontend-api-key' => 'wrong-key'])
            ->getJson('/api/tutorials')
            ->assertUnauthorized();

        // Valid API key -> returns ONLY published tutorial in active category, WITHOUT created_by/updated_by
        $res = $this->withHeaders(['x-frontend-api-key' => 'test-frontend-key'])
            ->getJson('/api/tutorials')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.title', 'Visible Tutorial');

        $row = $res->json('data.data.0');
        $this->assertArrayNotHasKey('created_by', $row);
        $this->assertArrayNotHasKey('updated_by', $row);
        $this->assertArrayNotHasKey('created_by', $row['category']);
        $this->assertArrayNotHasKey('updated_by', $row['category']);
    }
}
