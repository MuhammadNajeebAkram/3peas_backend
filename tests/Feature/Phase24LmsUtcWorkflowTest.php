<?php

namespace Tests\Feature;

use App\Http\Services\StudentClassAssignmentService;
use App\Http\Services\TeacherAssignmentEvaluationService;
use App\Http\Services\TeacherClassAssignmentService;
use App\Http\Services\TeacherClassAttendanceService;
use App\Http\Services\TeacherClassCalendarService;
use App\Http\Services\TeacherSubscriptionService;
use App\Models\TeacherClass;
use App\Models\TeacherClassEnrollment;
use App\Models\TeacherProfile;
use App\Models\TeacherSubscriptionFeature;
use App\Models\TeacherSubscriptionPlan;
use App\Models\WebUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase24LmsUtcWorkflowTest extends TestCase
{
    private TeacherProfile $teacher;
    private TeacherClass $class;
    private WebUser $teacherUser;
    private WebUser $student;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        Storage::fake('local');

        $this->createMinimalSchema();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_assignment_utc_persistence_and_edit_resave_round_trip(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 10, 0, 0, 'UTC'));
        $assignmentService = app(TeacherClassAssignmentService::class);
        $studentService = app(StudentClassAssignmentService::class);

        $created = $assignmentService->createAssignment($this->teacher, $this->class->id, [
            'title' => 'UTC Kinematics Set',
            'instructions' => 'Solve all problems.',
            'assignment_mode' => 'entire_class',
            'action' => 'publish',
            'due_at' => '2026-12-06 19:00:00', // 19:00 Asia/Karachi == 14:00 UTC
        ]);

        $assignmentId = $created['assignment']['id'];
        $raw = DB::table('teacher_class_assignments')->where('id', $assignmentId)->first();
        $this->assertSame('2026-12-06 14:00:00', $raw->due_at);
        $this->assertSame('2026-12-06 10:00:00', $raw->published_at);

        // Student detail returns valid ISO-8601 representing the exact 14:00Z instant
        $studentView = $studentService->showForStudent($this->student, $assignmentId);
        $this->assertSame(
            CarbonImmutable::parse('2026-12-06T14:00:00Z')->getTimestamp(),
            CarbonImmutable::parse($studentView['assignment']['due_at'])->getTimestamp()
        );

        // Edit & resave using Asia/Karachi input preserves exact UTC instant
        $assignmentService->updateAssignment($this->teacher, $this->class->id, $assignmentId, [
            'title' => 'UTC Kinematics Set Updated',
            'due_at' => '2026-12-06 19:00:00',
        ]);
        $rawAfterEdit = DB::table('teacher_class_assignments')->where('id', $assignmentId)->first();
        $this->assertSame('2026-12-06 14:00:00', $rawAfterEdit->due_at);
    }

    public function test_calendar_event_utc_persistence_edit_resave_and_feeds(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 10, 0, 0, 'UTC'));
        $calendarService = app(TeacherClassCalendarService::class);

        $created = $calendarService->createEvent($this->teacher, $this->class->id, [
            'title' => 'Live Physics Session',
            'event_type' => 'lesson',
            'starts_at' => '2026-12-06 19:00:00', // 14:00 UTC
            'ends_at' => '2026-12-06 20:30:00',   // 15:30 UTC
            'status' => 'published',
        ]);

        $eventId = $created['event']['source_id'];
        $raw = DB::table('teacher_class_calendar_events')->where('id', $eventId)->first();
        $this->assertSame('2026-12-06 14:00:00', $raw->starts_at);
        $this->assertSame('2026-12-06 15:30:00', $raw->ends_at);

        // Edit/resave must not shift either timestamp
        $calendarService->updateEvent($this->teacher, $this->class->id, $eventId, [
            'title' => 'Live Physics Session (Edited)',
            'starts_at' => '2026-12-06 19:00:00',
            'ends_at' => '2026-12-06 20:30:00',
        ]);
        $rawAfter = DB::table('teacher_class_calendar_events')->where('id', $eventId)->first();
        $this->assertSame('2026-12-06 14:00:00', $rawAfter->starts_at);
        $this->assertSame('2026-12-06 15:30:00', $rawAfter->ends_at);

        $teacherFeed = $calendarService->feedForTeacher($this->teacher, $this->class->id, [
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ]);
        $studentFeed = $calendarService->feedForStudent($this->student, [
            'class_id' => $this->class->id,
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ]);

        $this->assertCount(1, $teacherFeed['items']);
        $this->assertCount(1, $studentFeed['items']);
    }

    public function test_student_submission_and_evaluation_timestamps_are_utc(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 10, 0, 0, 'UTC'));
        $assignmentService = app(TeacherClassAssignmentService::class);
        $studentService = app(StudentClassAssignmentService::class);
        $evalService = app(TeacherAssignmentEvaluationService::class);

        $created = $assignmentService->createAssignment($this->teacher, $this->class->id, [
            'title' => 'Homework 1',
            'instructions' => 'Submit PDF or text.',
            'max_marks' => 20,
            'assignment_mode' => 'entire_class',
            'action' => 'publish',
            'due_at' => '2026-12-06 19:00:00', // 14:00:00 UTC
        ]);
        $assignmentId = $created['assignment']['id'];

        // Student draft at 13:30 UTC
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 13, 30, 0, 'UTC'));
        $studentService->saveDraft($this->student, $assignmentId, ['text_response' => 'Draft answer']);
        $subDraft = DB::table('teacher_class_assignment_submissions')->where('assignment_id', $assignmentId)->first();
        $this->assertSame('2026-12-06 13:30:00', $subDraft->last_saved_at);

        // Student submit at 13:50 UTC (10 min before 14:00 UTC deadline -> on time)
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 13, 50, 0, 'UTC'));
        $submitted = $studentService->submit($this->student, $assignmentId, ['text_response' => 'Final answer']);
        $this->assertFalse($submitted['submission']['is_late']);
        $subRow = DB::table('teacher_class_assignment_submissions')->where('assignment_id', $assignmentId)->first();
        $this->assertSame('2026-12-06 13:50:00', $subRow->first_submitted_at);
        $this->assertSame('2026-12-06 13:50:00', $subRow->submitted_at);

        // Teacher evaluates and releases at 14:15 UTC
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 14, 15, 0, 'UTC'));
        $evalService->evaluate($this->teacher, $this->class->id, $assignmentId, $this->student->id, [
            'action' => 'release',
            'obtained_marks' => 18,
            'feedback_text' => 'Well done.',
        ]);
        $evalRow = DB::table('teacher_class_assignment_evaluations')->where('assignment_id', $assignmentId)->first();
        $this->assertSame('2026-12-06 14:15:00', $evalRow->released_at);

        // Teacher reopens evaluation at 14:30 UTC
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 14, 30, 0, 'UTC'));
        $evalService->evaluate($this->teacher, $this->class->id, $assignmentId, $this->student->id, [
            'action' => 'reopen',
            'reason' => 'Rechecking question 2.',
        ]);
        $evalRowAfter = DB::table('teacher_class_assignment_evaluations')->where('id', $evalRow->id)->first();
        $this->assertSame('2026-12-06 14:30:00', $evalRowAfter->reopened_at);
    }

    public function test_attendance_timestamps_are_utc_and_session_date_is_preserved(): void
    {
        // 19:30 UTC == 00:30 PKT next day, explicit session_date stays date-only '2026-12-06'
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 19, 30, 0, 'UTC'));
        $attendanceService = app(TeacherClassAttendanceService::class);

        $created = $attendanceService->createSession($this->teacher, $this->class->id, [
            'session_date' => '2026-12-06',
            'start_time' => '19:00',
            'end_time' => '20:00',
            'title' => 'Evening Class',
            'records' => [
                ['student_web_user_id' => $this->student->id, 'status' => 'present'],
            ],
        ]);

        $sessionId = $created['session']['id'];
        $recRow = DB::table('teacher_class_attendance_records')->where('session_id', $sessionId)->first();
        $this->assertSame('2026-12-06 19:30:00', $recRow->marked_at);

        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 19, 45, 0, 'UTC'));
        $attendanceService->finalizeSession($this->teacher, $this->class->id, $sessionId);
        $sessFinal = DB::table('teacher_class_attendance_sessions')->where('id', $sessionId)->first();
        $this->assertSame('2026-12-06', $sessFinal->session_date);
        $this->assertSame('2026-12-06 19:45:00', $sessFinal->finalized_at);

        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 6, 19, 50, 0, 'UTC'));
        $attendanceService->reopenSession($this->teacher, $this->class->id, $sessionId, 'Fix typo');
        $sessReopen = DB::table('teacher_class_attendance_sessions')->where('id', $sessionId)->first();
        $this->assertSame('2026-12-06 19:50:00', $sessReopen->reopened_at);
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->timestamps();
        });
        Schema::create('web_users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('role')->default('student');
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('city_tbl', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('institute_tbl', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Schema::create('class_tbl', function (Blueprint $t) {
            $t->id();
            $t->string('class_name');
            $t->boolean('activate')->default(true);
            $t->timestamps();
        });
        Schema::create('subject_tbl', function (Blueprint $t) {
            $t->id();
            $t->string('subject_name');
            $t->boolean('activate')->default(true);
            $t->timestamps();
        });
        Schema::create('curriculum_board_tbl', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('activate')->default(true);
            $t->timestamps();
        });
        Schema::create('book_tbl', function (Blueprint $t) {
            $t->id();
            $t->string('book_name');
            $t->unsignedBigInteger('curriculum_board_id');
            $t->unsignedBigInteger('class_id');
            $t->unsignedBigInteger('subject_id');
            $t->boolean('activate')->default(true);
            $t->timestamps();
        });
        Schema::create('book_unit_tbl', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('book_id');
            $t->integer('unit_no')->default(1);
            $t->string('unit_name');
            $t->boolean('activate')->default(true);
            $t->timestamps();
        });
        Schema::create('book_unit_topic_tbl', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('unit_id');
            $t->string('topic_no', 30)->nullable();
            $t->string('topic_name');
            $t->boolean('activate')->default(true);
            $t->timestamps();
        });
        Schema::create('offered_classes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('class_id');
            $t->unsignedBigInteger('curriculum_board_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_free')->default(true);
            $t->timestamps();
        });
        Schema::create('offered_programs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('offered_class_id');
            $t->string('title')->default('Free Program');
            $t->integer('display_order')->default(1);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('program_subjects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('offered_program_id');
            $t->unsignedBigInteger('subject_id');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('user_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('offered_program_id');
            $t->string('status')->default('active');
            $t->date('started_at')->nullable();
            $t->date('expires_at')->nullable();
            $t->date('approved_at')->nullable();
            $t->timestamps();
        });

        foreach ([
            '2026_09_17_000001_create_teacher_profiles_table.php',
            '2026_11_10_000004_add_teacher_collection_permission_to_profiles.php',
            '2026_11_10_000001_create_teacher_classes_table.php',
            '2026_11_10_000002_create_teacher_subscription_tables.php',
            '2026_11_11_000001_create_teacher_class_enrollments_and_notifications_tables.php',
            '2026_11_11_000004_create_teacher_class_tests_and_questions_tables.php',
            '2026_11_11_000005_create_phase7d_test_delivery_and_attempts_tables.php',
            '2026_11_11_000007_create_phase7f_tables.php',
            '2026_11_12_000001_create_phase7g_gradebook_and_evaluations_tables.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
    }

    private function seedFixtures(): void
    {
        DB::table('class_tbl')->insert(['id' => 1, 'class_name' => 'Grade 10', 'activate' => 1]);
        DB::table('subject_tbl')->insert(['id' => 1, 'subject_name' => 'Physics', 'activate' => 1]);
        DB::table('curriculum_board_tbl')->insert(['id' => 1, 'name' => 'Punjab', 'activate' => 1]);
        DB::table('offered_classes')->insert(['id' => 1, 'class_id' => 1, 'curriculum_board_id' => 1, 'is_active' => 1, 'is_free' => 1]);
        DB::table('offered_programs')->insert(['id' => 1, 'offered_class_id' => 1, 'title' => 'Free Grade 10', 'display_order' => 1, 'is_active' => 1]);
        DB::table('program_subjects')->insert(['id' => 1, 'offered_program_id' => 1, 'subject_id' => 1, 'is_active' => 1]);

        $this->teacherUser = WebUser::create(['name' => 'Teacher One', 'email' => 't1@example.test', 'role' => 'teacher', 'status' => 'active']);
        $this->student = WebUser::create(['name' => 'Student One', 'email' => 's1@example.test', 'role' => 'student', 'status' => 'active']);

        $this->teacher = TeacherProfile::create([
            'web_user_id' => $this->teacherUser->id,
            'status' => 'active',
        ]);

        $plan = TeacherSubscriptionPlan::create([
            'code' => 'PRO_TEST',
            'name' => 'Pro Test Plan',
            'slug' => 'pro-test-plan',
            'price' => 0,
            'currency' => 'PKR',
            'billing_interval' => 'lifetime',
            'max_active_classes' => 10,
            'is_active' => true,
            'is_default' => true,
        ]);

        foreach (TeacherSubscriptionPlan::FEATURE_KEYS as $key) {
            TeacherSubscriptionFeature::create([
                'teacher_subscription_plan_id' => $plan->id,
                'feature_key' => $key,
                'is_enabled' => true,
            ]);
        }

        app(TeacherSubscriptionService::class)->assignDefaultFree($this->teacher->id);

        $this->class = TeacherClass::forceCreate([
            'teacher_profile_id' => $this->teacher->id,
            'name' => 'Physics Cohort A',
            'section' => 'A',
            'class_id' => 1,
            'subject_id' => 1,
            'curriculum_board_id' => 1,
            'class_code' => 'PHY-UTC-1',
            'is_active' => true,
        ]);

        TeacherClassEnrollment::forceCreate([
            'teacher_class_id' => $this->class->id,
            'student_web_user_id' => $this->student->id,
            'status' => TeacherClassEnrollment::STATUS_ACTIVE,
        ]);

        DB::table('user_subscriptions')->insert([
            'user_id' => $this->student->id,
            'offered_program_id' => 1,
            'status' => 'active',
            'started_at' => '2026-12-01',
            'expires_at' => '2027-12-31',
        ]);
    }
}
