<?php
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AiModelController;
use App\Http\Controllers\AiProviderController;
use App\Http\Controllers\AiRequestController;
use App\Http\Controllers\QuestionExplanationController;
use App\Http\Controllers\AiQuestionGenerationController;
use App\Http\Controllers\AdminActivityLogController;
use App\Http\Controllers\AdminTeacherSubscriptionController;
use App\Http\Controllers\AdminTeacherSubscriptionPlanController;
use App\Http\Controllers\AdminTeacherCollectionPermissionController;
use App\Http\Controllers\AdminStudentPaymentRequestController;
use App\Http\Controllers\AdminFinancialLedgerController;
use App\Http\Controllers\PaymentEvidenceController;
use App\Http\Controllers\AdminLoginLogController;
use App\Http\Controllers\AdminUserProfileController;
use App\Http\Controllers\AdminUserPreferenceController;
use App\Http\Controllers\AdminAuth\AuthController as AdminAuthController;
use App\Http\Controllers\ClassesController;
use App\Http\Controllers\SubjectsController;
use App\Http\Controllers\BoardsController;
use App\Http\Controllers\YearsController;
use App\Http\Controllers\PapersController;
use App\Http\Controllers\ExamSessionController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Authentication\WebUserAuthController;
use App\Http\Controllers\BooksController;
use App\Http\Controllers\UnitsController;
use App\Http\Controllers\TopicsController;
use App\Http\Controllers\SloDomainController;
use App\Http\Controllers\SloTopicController;
use App\Http\Controllers\QuestionTypesController;
use App\Http\Controllers\QuestionPresentationTypeController;
use App\Http\Controllers\QuestionsController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\NewsCategoryController;
use App\Http\Controllers\NewsTickerController;
use App\Http\Controllers\BlogsController;
use App\Http\Controllers\BlogsCategoryController;
use App\Http\Controllers\CityController;
use App\Http\Controllers\CognitiveDomainController;
use App\Http\Middleware\RefreshAuthTokenMiddleware;
use App\Http\Middleware\AttachJwtFromCookie;
use App\Http\Middleware\AuthenticateJwtCookieGuard;
use App\Http\Middleware\LogAdminActivity;
use App\Http\Controllers\CurriculumBoardController;
use App\Http\Controllers\DataEntryAssignmentController;
use App\Http\Controllers\DashboardItemController;
use App\Http\Controllers\DistrictController;
use App\Http\Controllers\DivisionController;
use App\Http\Controllers\HeardAboutController;
use App\Http\Controllers\InstituteController;
use App\Http\Controllers\ModelPapers\ModelPaperController;
use App\Http\Controllers\ModelPapers\ModelPaperQuestionController;
use App\Http\Controllers\OfferedClassesController;
use App\Http\Controllers\ProvinceController;
use App\Http\Controllers\StudyGroupController;
use App\Http\Controllers\StudyPlanController;
use App\Http\Controllers\StudySessionController;
use App\Http\Controllers\UserProfileController;
use App\Http\Controllers\TopicContentController;
use App\Http\Controllers\OfferedProgramController;
use App\Http\Controllers\RolePermissionController;
use App\Http\Controllers\LegacyPastPaperController;
use App\Http\Controllers\TstPastPaperController;
use App\Http\Controllers\ContactInquiryController;
use App\Http\Controllers\Admin\AdminContactInquiryController;
use App\Http\Controllers\Admin\TutorialCategoryController;
use App\Http\Controllers\Admin\TutorialController;
use App\Http\Middleware\CheckFrontendApiKey;

/*
Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
*/


Route::post('login', [AdminAuthController::class, 'login']);

// Admin authentication routes use the `api` guard and a dedicated JWT cookie.
Route::prefix('admin/auth')->group(function () {
    Route::post('login', [AdminAuthController::class, 'login']);

    Route::middleware([AttachJwtFromCookie::class . ':admin', AuthenticateJwtCookieGuard::class . ':admin', LogAdminActivity::class])->group(function () {
        Route::get('me', [AdminAuthController::class, 'me']);
        Route::prefix('teachers')->group(function () {
            Route::get('/', [\App\Http\Controllers\AdminTeacherController::class, 'index'])->middleware('permission:teachers.view');
            Route::post('/', [\App\Http\Controllers\AdminTeacherController::class, 'store'])->middleware('permission:teachers.approve');
            Route::post('/activate', [\App\Http\Controllers\AdminTeacherController::class, 'activate'])->middleware('permission:teachers.approve');
            Route::get('/{id}', [\App\Http\Controllers\AdminTeacherController::class, 'show'])->whereNumber('id')->middleware('permission:teachers.view');
            Route::post('/{id}/activate', [\App\Http\Controllers\AdminTeacherController::class, 'activate'])->whereNumber('id')->middleware('permission:teachers.approve');
            Route::post('/{id}/status', [\App\Http\Controllers\AdminTeacherController::class, 'status'])->whereNumber('id')->middleware('permission:teachers.approve');
            Route::post('/{id}/collection-code', [\App\Http\Controllers\AdminTeacherController::class, 'code'])->whereNumber('id')
                ->middleware(['permission:teachers.approve', 'permission:teacher-collection-permissions.manage']);
            Route::get('/{id}/collections', [\App\Http\Controllers\TeacherSettlementController::class, 'adminCollections'])->whereNumber('id')->middleware('permission:teacher-settlements.view');
            Route::get('/{id}/payments', [\App\Http\Controllers\AdminTeacherController::class, 'payments'])->whereNumber('id')->middleware('permission:teachers.view');
            Route::get('/{id}/payments/{paymentId}', [\App\Http\Controllers\AdminTeacherController::class, 'paymentDetail'])->whereNumber(['id', 'paymentId'])->middleware('permission:teachers.view');
            Route::get('/{id}/payments/{paymentId}/proof', [PaymentEvidenceController::class, 'adminTeacherPayment'])->whereNumber(['id', 'paymentId'])->middleware('permission:teachers.view');
            Route::get('/{id}/settlements', [\App\Http\Controllers\AdminTeacherController::class, 'settlements'])->whereNumber('id')->middleware('permission:teachers.view');
            Route::get('/{id}/settlements/{settlementId}/proof', [\App\Http\Controllers\TeacherSettlementController::class, 'adminTeacherSettlementProof'])->whereNumber(['id', 'settlementId'])->middleware('permission:teachers.view');
        });
        Route::prefix('teacher-settlements')->group(function () {
            Route::get('/', [\App\Http\Controllers\TeacherSettlementController::class, 'adminIndex'])->middleware('permission:teacher-settlements.view');
            Route::get('/{id}/proof', [\App\Http\Controllers\TeacherSettlementController::class, 'adminProof'])->whereNumber('id')->middleware('permission:teacher-settlements.view');
            Route::post('/{id}/confirm', [\App\Http\Controllers\TeacherSettlementController::class, 'confirm'])->whereNumber('id')->middleware('permission:teacher-settlements.review');
            Route::post('/{id}/reject', [\App\Http\Controllers\TeacherSettlementController::class, 'reject'])->whereNumber('id')->middleware('permission:teacher-settlements.review');
        });
        Route::prefix('teacher-subscription-plans')->group(function () {
            Route::get('/', [AdminTeacherSubscriptionPlanController::class, 'index'])->middleware('permission:teacher-subscription-plans.view');
            Route::post('/', [AdminTeacherSubscriptionPlanController::class, 'store'])->middleware(['permission:teacher-subscription-plans.manage', 'throttle:30,1']);
            Route::get('/{id}', [AdminTeacherSubscriptionPlanController::class, 'show'])->whereNumber('id')->middleware('permission:teacher-subscription-plans.view');
            Route::put('/{id}', [AdminTeacherSubscriptionPlanController::class, 'update'])->whereNumber('id')->middleware(['permission:teacher-subscription-plans.manage', 'throttle:30,1']);
            Route::patch('/{id}/status', [AdminTeacherSubscriptionPlanController::class, 'status'])->whereNumber('id')->middleware('permission:teacher-subscription-plans.manage');
            Route::patch('/{id}/default', [AdminTeacherSubscriptionPlanController::class, 'makeDefault'])->whereNumber('id')->middleware('permission:teacher-subscription-plans.manage');
        });
        Route::prefix('teacher-collection-permissions')->group(function () {
            Route::get('/{teacherProfileId}', [AdminTeacherCollectionPermissionController::class, 'show'])
                ->whereNumber('teacherProfileId')->middleware('permission:teacher-collection-permissions.view,teacher-collection-permissions.manage');
            Route::post('/{teacherProfileId}/enable', [AdminTeacherCollectionPermissionController::class, 'enable'])
                ->whereNumber('teacherProfileId')->middleware('permission:teacher-collection-permissions.manage');
            Route::post('/{teacherProfileId}/disable', [AdminTeacherCollectionPermissionController::class, 'disable'])
                ->whereNumber('teacherProfileId')->middleware('permission:teacher-collection-permissions.manage');
        });
        Route::prefix('academic-reports')->middleware('permission:academic-reports.view')->group(function () {
            Route::get('/overview', [\App\Http\Controllers\Admin\AdminAcademicReportController::class, 'overview']);
            Route::get('/classes', [\App\Http\Controllers\Admin\AdminAcademicReportController::class, 'classes']);
            Route::get('/classes/{classId}', [\App\Http\Controllers\Admin\AdminAcademicReportController::class, 'classReport'])->whereNumber('classId');
            Route::get('/students/{studentWebUserId}', [\App\Http\Controllers\Admin\AdminAcademicReportController::class, 'studentReport'])->whereNumber('studentWebUserId');
        });
        Route::prefix('question-reports')->group(function () {
            Route::get('/summary', [\App\Http\Controllers\Admin\AdminQuestionReportController::class, 'summary'])
                ->middleware('permission:question-reports.view,question-reports.manage');
            Route::get('/', [\App\Http\Controllers\Admin\AdminQuestionReportController::class, 'index'])
                ->middleware('permission:question-reports.view,question-reports.manage');
            Route::get('/questions/{questionId}/count', [\App\Http\Controllers\Admin\AdminQuestionReportController::class, 'questionReportCount'])
                ->whereNumber('questionId')->middleware('permission:question-reports.view,question-reports.manage');
            Route::get('/{id}', [\App\Http\Controllers\Admin\AdminQuestionReportController::class, 'show'])
                ->whereNumber('id')->middleware('permission:question-reports.view,question-reports.manage');
            Route::post('/{id}/status', [\App\Http\Controllers\Admin\AdminQuestionReportController::class, 'updateStatus'])
                ->whereNumber('id')->middleware('permission:question-reports.manage');
            Route::post('/{id}/notes', [\App\Http\Controllers\Admin\AdminQuestionReportController::class, 'addNote'])
                ->whereNumber('id')->middleware('permission:question-reports.manage');
            Route::post('/bulk-status', [\App\Http\Controllers\Admin\AdminQuestionReportController::class, 'bulkUpdate'])
                ->middleware('permission:question-reports.manage');
        });
        Route::prefix('contact-inquiries')->group(function () {
            Route::get('/', [AdminContactInquiryController::class, 'index']);
            Route::get('/{id}', [AdminContactInquiryController::class, 'show'])->whereNumber('id');
            Route::patch('/{id}/status', [AdminContactInquiryController::class, 'updateStatus'])->whereNumber('id');
            Route::delete('/{id}', [AdminContactInquiryController::class, 'destroy'])->whereNumber('id');
        });
        Route::prefix('teacher-subscriptions')->group(function () {
            Route::get('/', [AdminTeacherSubscriptionController::class, 'index'])->middleware('permission:teacher-subscriptions.view');
            Route::get('/{teacherProfileId}/history', [AdminTeacherSubscriptionController::class, 'history'])->whereNumber('teacherProfileId')->middleware('permission:teacher-subscriptions.history.view');
            Route::get('/{teacherProfileId}', [AdminTeacherSubscriptionController::class, 'show'])->whereNumber('teacherProfileId')->middleware('permission:teacher-subscriptions.view');
            Route::post('/{teacherProfileId}/assign', [AdminTeacherSubscriptionController::class, 'assign'])->whereNumber('teacherProfileId')->middleware(['permission:teacher-subscriptions.manage', 'throttle:10,1']);
            Route::post('/{subscriptionId}/extend', [AdminTeacherSubscriptionController::class, 'extend'])->whereNumber('subscriptionId')->middleware(['permission:teacher-subscriptions.manage', 'throttle:10,1']);
            Route::post('/{subscriptionId}/suspend', [AdminTeacherSubscriptionController::class, 'suspend'])->whereNumber('subscriptionId')->middleware('permission:teacher-subscriptions.manage');
            Route::post('/{subscriptionId}/reactivate', [AdminTeacherSubscriptionController::class, 'reactivate'])->whereNumber('subscriptionId')->middleware('permission:teacher-subscriptions.manage');
            Route::post('/{subscriptionId}/cancel', [AdminTeacherSubscriptionController::class, 'cancel'])->whereNumber('subscriptionId')->middleware('permission:teacher-subscriptions.manage');
        });
        Route::prefix('student-payment-requests')->group(function () {
            Route::get('/', [AdminStudentPaymentRequestController::class, 'index'])->middleware('permission:student-payment-requests.view,student-payment-requests.review');
            Route::get('/{id}', [AdminStudentPaymentRequestController::class, 'show'])->whereNumber('id')->middleware('permission:student-payment-requests.view,student-payment-requests.review');
            Route::get('/{id}/proof', [PaymentEvidenceController::class, 'admin'])->whereNumber('id')->middleware('permission:student-payment-requests.view,student-payment-requests.review');
            Route::post('/{id}/approve', [AdminStudentPaymentRequestController::class, 'approve'])->whereNumber('id')->middleware('permission:student-payment-requests.review');
            Route::post('/{id}/reject', [AdminStudentPaymentRequestController::class, 'reject'])->whereNumber('id')->middleware('permission:student-payment-requests.review');
            Route::get('/{id}/receipt', [AdminStudentPaymentRequestController::class, 'receipt'])->whereNumber('id')->middleware('permission:student-payment-requests.view,student-payment-requests.review');
            Route::post('/{id}/resend-receipt', [AdminStudentPaymentRequestController::class, 'resendReceipt'])->whereNumber('id')->middleware('permission:student-payment-requests.review');
        });
        Route::prefix('financial-ledger')->middleware('permission:student-payment-requests.view,student-payment-requests.review,payments.view')->group(function () {
            Route::get('/overview', [AdminFinancialLedgerController::class, 'overview']);
            Route::get('/transactions/{id}', [AdminFinancialLedgerController::class, 'showTransaction'])->whereNumber('id');
            Route::post('/transactions/{id}/reverse', [AdminFinancialLedgerController::class, 'reverseTransaction'])->whereNumber('id')->middleware('permission:student-payment-requests.review');
            Route::post('/recognize-revenue', [AdminFinancialLedgerController::class, 'recognizeRevenue'])->middleware('permission:student-payment-requests.review');
        });
        Route::prefix('ai-providers')->group(function () {
            Route::get('/all', [AiProviderController::class, 'index'])->middleware('permission:ai-providers.view,questions.create');
            Route::post('/add', [AiProviderController::class, 'store'])->middleware('permission:ai-providers.create');
            Route::get('/{id}', [AiProviderController::class, 'show'])->whereNumber('id')->middleware('permission:ai-providers.view');
            Route::post('/update/{id}', [AiProviderController::class, 'update'])->whereNumber('id')->middleware('permission:ai-providers.update');
            Route::delete('/delete/{id}', [AiProviderController::class, 'destroy'])->whereNumber('id')->middleware('permission:ai-providers.delete');
            Route::post('/test/{id}', [AiProviderController::class, 'testConnection'])->whereNumber('id')->middleware(['permission:ai-providers.test', 'throttle:10,1']);
        });
        Route::prefix('ai-models')->group(function () {
            Route::get('/all', [AiModelController::class, 'index'])->middleware('permission:ai-models.view,questions.create');
            Route::get('/active', [AiModelController::class, 'active'])->middleware('permission:ai-models.view,questions.create');
            Route::post('/add', [AiModelController::class, 'store'])->middleware('permission:ai-models.create');
            Route::get('/{id}', [AiModelController::class, 'show'])->whereNumber('id')->middleware('permission:ai-models.view');
            Route::post('/update/{id}', [AiModelController::class, 'update'])->whereNumber('id')->middleware('permission:ai-models.update');
            Route::delete('/delete/{id}', [AiModelController::class, 'destroy'])->whereNumber('id')->middleware('permission:ai-models.delete');
        });

        Route::prefix('ai-requests')->group(function () {
            Route::get('/all', [AiRequestController::class, 'index'])->middleware('permission:ai-requests.view');
            Route::post('/add', [AiRequestController::class, 'store'])->middleware('permission:ai-requests.create');
            Route::get('/{id}', [AiRequestController::class, 'show'])->whereNumber('id')->middleware('permission:ai-requests.view');
            Route::post('/update/{id}', [AiRequestController::class, 'update'])->whereNumber('id')->middleware('permission:ai-requests.update');
            Route::delete('/delete/{id}', [AiRequestController::class, 'destroy'])->whereNumber('id')->middleware('permission:ai-requests.delete');
        });
        Route::prefix('receipt-extraction-ai')->group(function () {
            Route::get('/', [\App\Http\Controllers\AdminReceiptExtractionAiController::class, 'show'])
                ->middleware('permission:receipt-extraction-ai.view');
            Route::get('/models', [\App\Http\Controllers\AdminReceiptExtractionAiController::class, 'models'])
                ->middleware('permission:receipt-extraction-ai.view');
            Route::put('/', [\App\Http\Controllers\AdminReceiptExtractionAiController::class, 'update'])
                ->middleware(['permission:receipt-extraction-ai.update', 'throttle:20,1']);
            Route::post('/test-connection', [\App\Http\Controllers\AdminReceiptExtractionAiController::class, 'testConnection'])
                ->middleware(['permission:receipt-extraction-ai.test', 'throttle:10,1']);
        });
        Route::post('logout', [AdminAuthController::class, 'logout']);
        Route::get('profile', [AdminUserProfileController::class, 'show']);
        Route::post('profile/update', [AdminUserProfileController::class, 'update']);
        Route::get('preferences', [AdminUserPreferenceController::class, 'show']);
        Route::post('preferences/update', [AdminUserPreferenceController::class, 'update']);
        Route::get('preferences/dashboard-items', [AdminUserPreferenceController::class, 'getDashboardItems']);
        Route::post('preferences/dashboard-items/sync', [AdminUserPreferenceController::class, 'syncDashboardItems']);
        Route::post('media/presign', [NewsController::class, 'presignMediaUpload'])->middleware('permission:admin.media.presign');
        Route::post('media/delete', [NewsController::class, 'deleteMediaUpload'])->middleware('permission:admin.media.delete');

        Route::prefix('roles')->group(function () {
            Route::get('/all', [RolePermissionController::class, 'getRoles'])->middleware('permission:roles.view');
            Route::post('/add', [RolePermissionController::class, 'saveRole'])->middleware('permission:roles.create');
            Route::post('/update/{id}', [RolePermissionController::class, 'updateRole'])->middleware('permission:roles.update');
            Route::delete('/delete/{id}', [RolePermissionController::class, 'deleteRole'])->middleware('permission:roles.delete');
            Route::post('/{id}/permissions', [RolePermissionController::class, 'syncRolePermissions'])->middleware('permission:roles.assign-permissions');
            Route::post('/{id}/permission-scopes', [RolePermissionController::class, 'syncRolePermissionScopes'])->middleware('permission:roles.assign-permission-scopes');
            Route::post('/{id}/dashboard-items', [RolePermissionController::class, 'syncRoleDashboardItems'])->middleware('permission:roles.assign-dashboard-items');
        });

        Route::prefix('permissions')->group(function () {
            Route::get('/all', [RolePermissionController::class, 'getPermissions'])->middleware('permission:permissions.view');
        });

        Route::prefix('dashboard-items')->group(function () {
            Route::get('/all', [DashboardItemController::class, 'getDashboardItems'])->middleware('permission:dashboard-items.view');
            Route::get('/my', [DashboardItemController::class, 'getMyDashboardItems'])->middleware('permission:dashboard.view');
            Route::post('/question-types/by-book', [DashboardItemController::class, 'getQuestionTypeSummaryByBook'])->middleware('permission:dashboard-question-analytics.view');
            Route::post('/question-types/by-unit', [DashboardItemController::class, 'getQuestionTypeSummaryByUnit'])->middleware('permission:dashboard-question-analytics.view');
            Route::post('/question-types/by-creator', [DashboardItemController::class, 'getQuestionTypeSummaryByCreator'])->middleware('permission:dashboard-question-analytics.view');
        });

        Route::prefix('admin-user')->group(function () {
            Route::get('/all', [AdminUserController::class, 'getAdminUsers'])->middleware('permission:admin-users.view');
            Route::post('/add', [AdminUserController::class, 'saveAdminUser'])->middleware('permission:admin-users.create');
            Route::post('/update/{id}', [AdminUserController::class, 'updateAdminUser'])->middleware('permission:admin-users.update');
            Route::post('/activate', [AdminUserController::class, 'activateAdminUser'])->middleware('permission:admin-users.activate');
            Route::get('/profile/{id}', [AdminUserProfileController::class, 'showByUser'])->middleware('permission:admin-users.view');
            Route::post('/profile/update/{id}', [AdminUserProfileController::class, 'updateByUser'])->middleware('permission:admin-users.update');
        });

        Route::prefix('admin-users')->group(function () {
            Route::get('/all', [AdminUserController::class, 'getAdminUsers'])->middleware('permission:admin-users.view');
            Route::post('/add', [AdminUserController::class, 'saveAdminUser'])->middleware('permission:admin-users.create');
            Route::post('/update/{id}', [AdminUserController::class, 'updateAdminUser'])->middleware('permission:admin-users.update');
            Route::post('/activate', [AdminUserController::class, 'activateAdminUser'])->middleware('permission:admin-users.activate');
            Route::get('/profile/{id}', [AdminUserProfileController::class, 'showByUser'])->middleware('permission:admin-users.view');
            Route::post('/profile/update/{id}', [AdminUserProfileController::class, 'updateByUser'])->middleware('permission:admin-users.update');
        });

        Route::prefix('admin-login-logs')->group(function () {
            Route::get('/all', [AdminLoginLogController::class, 'getAdminLoginLogs'])->middleware('permission:admin-login-logs.view');
        });

        Route::prefix('admin-activity-logs')->group(function () {
            Route::get('/my', [AdminActivityLogController::class, 'getMyActivityLogs'])->middleware('permission:dashboard.view');
        });

        Route::prefix('data-entry-assignments')->group(function () {
            Route::get('/dashboard', [DataEntryAssignmentController::class, 'getOperatorDashboard'])->middleware('permission:data-entry-dashboard.view');
            Route::get('/all', [DataEntryAssignmentController::class, 'getAssignments'])->middleware('permission:data-entry-assignments.view');
            Route::post('/add', [DataEntryAssignmentController::class, 'saveAssignment'])->middleware('permission:data-entry-assignments.create');
            Route::get('/{id}', [DataEntryAssignmentController::class, 'getAssignmentById'])->middleware('permission:data-entry-assignments.view');
            Route::post('/update/{id}', [DataEntryAssignmentController::class, 'updateAssignment'])->middleware('permission:data-entry-assignments.update');
            Route::post('/status/{id}', [DataEntryAssignmentController::class, 'updateAssignmentStatus'])->middleware('permission:data-entry-assignments.update');
            Route::post('/{id}/items/add', [DataEntryAssignmentController::class, 'addAssignmentItem'])->middleware('permission:data-entry-assignments.submit');
            Route::post('/items/{itemId}/review', [DataEntryAssignmentController::class, 'reviewAssignmentItem'])->middleware('permission:data-entry-assignments.review');
            Route::post('/{id}/payments/add', [DataEntryAssignmentController::class, 'recordAssignmentPayment'])->middleware('permission:data-entry-assignments.pay');
        });

        Route::prefix('web-user')->group(function () {
            Route::get('/all', [WebUserAuthController::class, 'getAllUsersDataByAdmin'])->middleware('permission:web-users.view');
            Route::post('/create', [WebUserAuthController::class, 'saveUserDataByAdmin'])->middleware('permission:web-users.create');
            Route::post('/update', [WebUserAuthController::class, 'updateUserDataByAdmin'])->middleware('permission:web-users.update');
            Route::post('/subscription/approve', [WebUserAuthController::class, 'approveStudentSubscriptionByAdmin'])->middleware('permission:student-payment-requests.review');
            Route::get('/user/{id}', [WebUserAuthController::class, 'getUserDataByAdmin'])->middleware('permission:web-users.view');
            Route::get('/{id}/role-change-preview', [\App\Http\Controllers\AdminWebUserRoleController::class, 'preview'])
                ->whereNumber('id')
                ->middleware('permission:web-users.change-role');
            Route::post('/{id}/change-role', [\App\Http\Controllers\AdminWebUserRoleController::class, 'changeRole'])
                ->whereNumber('id')
                ->middleware(['permission:web-users.change-role', 'throttle:20,1']);
        });
       
       
        Route::prefix('news')->group(function () {
            Route::get('/all', [NewsController::class, 'getAllNewsForAdmin'])->middleware('permission:news.view');
            Route::post('/add', [NewsController::class, 'saveNewsFromAdmin'])->middleware('permission:news.create');
            Route::get('/{id}', [NewsController::class, 'getNewsForAdminById'])->middleware('permission:news.view');
            Route::post('/update/{id}', [NewsController::class, 'updateNewsFromAdmin'])->middleware('permission:news.update');
            Route::post('/activate', [NewsController::class, 'activateNews'])->middleware('permission:news.activate');

            Route::prefix('ticker')->group(function () {
                Route::get('/all', [NewsTickerController::class, 'getAllTickersForAdmin'])->middleware('permission:news-tickers.view');
                Route::get('/news-options', [NewsTickerController::class, 'getNewsOptionsForTicker'])->middleware('permission:news.view');
                Route::post('/add', [NewsTickerController::class, 'saveTickerForAdmin'])->middleware('permission:news-tickers.create');
                Route::post('/update/{id}', [NewsTickerController::class, 'updateTickerForAdmin'])->middleware('permission:news-tickers.update');
                Route::delete('/delete/{id}', [NewsTickerController::class, 'deleteTickerForAdmin'])->middleware('permission:news-tickers.delete');
            });
            
            Route::prefix('category')->group(function () {
                Route::get('/all', [NewsCategoryController::class, 'getAllNewsCategoryForAdmin'])->middleware('permission:news-categories.view');
                Route::post('/add', [NewsCategoryController::class, 'saveNewsCategoryForAdmin'])->middleware('permission:news-categories.create');
                Route::post('/update/{id}', [NewsCategoryController::class, 'updateNewsCategoryForAdmin'])->middleware('permission:news-categories.update');
                Route::delete('/delete/{id}', [NewsCategoryController::class, 'deleteNewsCategoryForAdmin'])->middleware('permission:news-categories.delete');
                Route::get('/active', [NewsCategoryController::class, 'getActiveNewsCategoryForAdmin'])->middleware('permission:news-categories.view');
            });
            
        });

        Route::prefix('class')->group(function () {
            Route::get('/all', [ClassesController::class, 'getClassesForAdmin'])->middleware('permission:classes.view');
            Route::get('/active', [ClassesController::class, 'getActiveClassesForAdmin'])->middleware('permission:classes.view');
            Route::post('/add', [ClassesController::class, 'saveClassForAdmin'])->middleware('permission:classes.create');
            Route::post('/update/{id}', [ClassesController::class, 'updateClassForAdmin'])->middleware('permission:classes.update');
        });

        Route::prefix('curriculum-board')->group(function () {
            Route::get('/all', [CurriculumBoardController::class, 'getAllCurriculumBoardsForAdmin'])->middleware('permission:curriculum-boards.view');
            Route::get('/active', [CurriculumBoardController::class, 'getActiveCurriculumBoardsForAdmin'])->middleware('permission:curriculum-boards.view');
            Route::post('/add', [CurriculumBoardController::class, 'saveCurriculumBoardForAdmin'])->middleware('permission:curriculum-boards.create');
            Route::post('/update/{id}', [CurriculumBoardController::class, 'updateCurriculumBoardForAdmin'])->middleware('permission:curriculum-boards.update');
            Route::post('/activate', [CurriculumBoardController::class, 'activateCurriculumBoardForAdmin'])->middleware('permission:curriculum-boards.activate');
        });

        Route::prefix('subject')->group(function () {
            Route::get('/all', [SubjectsController::class, 'getSubjectsForAdmin'])->middleware('permission:subjects.view');
            Route::get('/active', [SubjectsController::class, 'getActiveSubjectsForAdmin'])->middleware('permission:subjects.view');
            Route::post('/add', [SubjectsController::class, 'saveSubjectForAdmin'])->middleware('permission:subjects.create');
            Route::post('/update/{id}', [SubjectsController::class, 'updateSubjectForAdmin'])->middleware('permission:subjects.update');
            Route::post('/activate', [SubjectsController::class, 'activateSubjectForAdmin'])->middleware('permission:subjects.activate');
        });

        Route::prefix('book')->group(function () {
            Route::get('/all', [BooksController::class, 'getBooksForAdmin'])->middleware('permission:books.view');
            Route::get('/active', [BooksController::class, 'getActiveBooksForAdmin'])->middleware('permission:books.view');
            Route::post('/add', [BooksController::class, 'saveBookForAdmin'])->middleware('permission:books.create');
            Route::post('/update/{id}', [BooksController::class, 'updateBookForAdmin'])->middleware('permission:books.update');
            Route::post('/activate', [BooksController::class, 'activateBookForAdmin'])->middleware('permission:books.activate');
        });

        Route::prefix('book-unit')->group(function () {
            Route::get('/all', [UnitsController::class, 'getUnitsForAdmin'])->middleware('permission:units.view');
            Route::get('/active', [UnitsController::class, 'getActiveUnitsForAdmin'])->middleware('permission:units.view');
            Route::post('/add', [UnitsController::class, 'saveUnitForAdmin'])->middleware('permission:units.create');
            Route::post('/bulk-import', [UnitsController::class, 'bulkImportUnitsForAdmin'])->middleware('permission:units.create');
            Route::post('/update/{id}', [UnitsController::class, 'updateUnitForAdmin'])->middleware('permission:units.update');
            Route::post('/activate', [UnitsController::class, 'activateUnitForAdmin'])->middleware('permission:units.activate');
        });

        Route::prefix('topic')->group(function () {
            Route::get('/all', [TopicsController::class, 'getTopicsForAdmin'])->middleware('permission:topics.view');
            Route::get('/active', [TopicsController::class, 'getActiveTopicsForAdmin'])->middleware('permission:topics.view');
            Route::post('/add', [TopicsController::class, 'saveTopicForAdmin'])->middleware('permission:topics.create');
            Route::post('/bulk-import', [TopicsController::class, 'bulkImportTopicsForAdmin'])->middleware('permission:topics.create');
            Route::post('/update/{id}', [TopicsController::class, 'updateTopicForAdmin'])->middleware('permission:topics.update');
            Route::post('/activate', [TopicsController::class, 'activateTopicForAdmin'])->middleware('permission:topics.activate');
        });

        Route::prefix('slo-domain')->group(function () {
            Route::get('/all', [SloDomainController::class, 'getDomainsForAdmin'])->middleware('permission:slo-domains.view');
            Route::get('/active', [SloDomainController::class, 'getActiveDomains'])->middleware('permission:slo-domains.view');
            Route::post('/add', [SloDomainController::class, 'saveDomainForAdmin'])->middleware('permission:slo-domains.create');
            Route::post('/bulk-import', [SloDomainController::class, 'bulkImportDomainsForAdmin'])->middleware('permission:slo-domains.create');
            Route::post('/update/{id}', [SloDomainController::class, 'updateDomainForAdmin'])->middleware('permission:slo-domains.update');
            Route::post('/activate', [SloDomainController::class, 'activateDomainForAdmin'])->middleware('permission:slo-domains.activate');
            Route::delete('/delete/{id}', [SloDomainController::class, 'deleteDomainForAdmin'])->middleware('permission:slo-domains.delete');
        });

        Route::prefix('slo-topic')->group(function () {
            Route::get('/all', [SloTopicController::class, 'getTopicsForAdmin'])->middleware('permission:slo-topics.view');
            Route::get('/active', [SloTopicController::class, 'getActiveTopics'])->middleware('permission:slo-topics.view');
            Route::get('/by-unit/{unit_id}', [SloTopicController::class, 'getSloTopicsByUnit'])->middleware('permission:slo-topics.view');
            Route::post('/add', [SloTopicController::class, 'saveTopicForAdmin'])->middleware('permission:slo-topics.create');
            Route::post('/bulk-import', [SloTopicController::class, 'bulkImportTopicsForAdmin'])->middleware('permission:slo-topics.create');
            Route::post('/update/{id}', [SloTopicController::class, 'updateTopicForAdmin'])->middleware('permission:slo-topics.update');
            Route::post('/activate', [SloTopicController::class, 'activateTopicForAdmin'])->middleware('permission:slo-topics.activate');
            Route::delete('/delete/{id}', [SloTopicController::class, 'deleteTopicForAdmin'])->middleware('permission:slo-topics.delete');
        });

        Route::prefix('board')->group(function () {
            Route::get('/active', [BoardsController::class, 'getBoards'])->middleware('permission:exam-boards.view');
        });

        Route::prefix('exam-board')->group(function () {
            Route::get('/all', [BoardsController::class, 'getAllBoards'])->middleware('permission:exam-boards.view');
            Route::post('/add', [BoardsController::class, 'saveBoard'])->middleware('permission:exam-boards.create');
            Route::post('/update', [BoardsController::class, 'editBoard'])->middleware('permission:exam-boards.update');
            Route::post('/activate', [BoardsController::class, 'activateBoard'])->middleware('permission:exam-boards.activate');
        });

        Route::prefix('exam-session')->group(function () {
            Route::get('/all', [ExamSessionController::class, 'getAllExamSessions'])->middleware('permission:exam-sessions.view');
            Route::get('/active', [ExamSessionController::class, 'getExamSessions'])->middleware('permission:exam-sessions.view');
            Route::post('/add', [ExamSessionController::class, 'saveSession'])->middleware('permission:exam-sessions.create');
            Route::post('/update', [ExamSessionController::class, 'editSession'])->middleware('permission:exam-sessions.update');
            Route::post('/activate', [ExamSessionController::class, 'activateSession'])->middleware('permission:exam-sessions.activate');
        });

        Route::prefix('tst-past-papers')->group(function () {
            Route::get('/all', [TstPastPaperController::class, 'getAllPastPapersForAdmin'])->middleware('permission:tst-past-papers.view');
            Route::post('/add', [TstPastPaperController::class, 'savePastPaperForAdmin'])->middleware('permission:tst-past-papers.create');
            Route::post('/bulk-curriculum-board', [TstPastPaperController::class, 'bulkAssignCurriculumBoard'])->middleware('permission:tst-past-papers.assign-curriculum,tst-past-papers.update');
            Route::get('/{id}/curriculum-audit', [TstPastPaperController::class, 'curriculumAudit'])->whereNumber('id')->middleware('permission:tst-past-papers.view');
            Route::post('/{id}/curriculum-board', [TstPastPaperController::class, 'assignCurriculumBoard'])->whereNumber('id')->middleware('permission:tst-past-papers.assign-curriculum,tst-past-papers.update');
            Route::get('/{id}', [TstPastPaperController::class, 'getPastPaperForAdminById'])->whereNumber('id')->middleware('permission:tst-past-papers.view');
            Route::post('/update/{id}', [TstPastPaperController::class, 'updatePastPaperForAdmin'])->middleware('permission:tst-past-papers.update');
            Route::post('/activate/{id}', [TstPastPaperController::class, 'activatePastPaperForAdmin'])->middleware('permission:tst-past-papers.activate');
            Route::delete('/delete/{id}', [TstPastPaperController::class, 'deletePastPaperForAdmin'])->middleware('permission:tst-past-papers.delete');
            Route::post('/{pastPaperId}/pages/add', [TstPastPaperController::class, 'savePageForAdmin'])->middleware('permission:tst-past-papers.update');
            Route::post('/pages/update/{pageId}', [TstPastPaperController::class, 'updatePageForAdmin'])->middleware('permission:tst-past-papers.update');
            Route::delete('/pages/delete/{pageId}', [TstPastPaperController::class, 'deletePageForAdmin'])->middleware('permission:tst-past-papers.update');
        });

        Route::prefix('legacy-past-papers')->group(function () {
            Route::get('/all', [LegacyPastPaperController::class, 'index'])->middleware('permission:legacy-past-papers.view');
            Route::post('/bulk-curriculum-board', [LegacyPastPaperController::class, 'bulkAssignCurriculumBoard'])->middleware('permission:legacy-past-papers.assign-curriculum');
            Route::get('/{id}/curriculum-audit', [LegacyPastPaperController::class, 'curriculumAudit'])->whereNumber('id')->middleware('permission:legacy-past-papers.view');
            Route::post('/{id}/curriculum-board', [LegacyPastPaperController::class, 'assignCurriculumBoard'])->whereNumber('id')->middleware('permission:legacy-past-papers.assign-curriculum');
            Route::get('/{id}', [LegacyPastPaperController::class, 'show'])->whereNumber('id')->middleware('permission:legacy-past-papers.view');
        });

        Route::prefix('question-type')->group(function () {
            Route::get('/all', [QuestionTypesController::class, 'getAllTypes'])->middleware('permission:question-types.view');
        });

        Route::prefix('question-presentation-type')->group(function () {
            Route::get('/all', [QuestionPresentationTypeController::class, 'getAllPresentationTypes'])->middleware('permission:question-presentation-types.view');
            Route::get('/active', [QuestionPresentationTypeController::class, 'getActivePresentationTypes'])->middleware('permission:question-presentation-types.view');
            Route::post('/add', [QuestionPresentationTypeController::class, 'savePresentationType'])->middleware('permission:question-presentation-types.create');
            Route::post('/update/{id}', [QuestionPresentationTypeController::class, 'updatePresentationType'])->middleware('permission:question-presentation-types.update');
            Route::post('/activate', [QuestionPresentationTypeController::class, 'activatePresentationType'])->middleware('permission:question-presentation-types.activate');
        });

        Route::prefix('cognitive-domain')->group(function () {
            Route::get('/all', [CognitiveDomainController::class, 'getDomain'])->middleware('permission:cognitive-domains.view');
        });

        Route::prefix('topic-content')->group(function () {
            Route::get('/all', [TopicContentController::class, 'getAllContents'])->middleware('permission:topic-content.view');
            Route::get('/by-topic/{topic_id}', [TopicContentController::class, 'getContentsByTopic'])->middleware('permission:topic-content.view');
            Route::post('/add', [TopicContentController::class, 'saveContent'])->middleware('permission:topic-content.create');
            Route::post('/update/{id}', [TopicContentController::class, 'updateContent'])->middleware('permission:topic-content.update');
            Route::post('/activate', [TopicContentController::class, 'activateTopicContent'])->middleware('permission:topic-content.activate');

            Route::prefix('structure')->group(function () {
                Route::get('/by-topic/{topic_id}', [TopicContentController::class, 'getTopicContentStructures'])->middleware('permission:topic-content.view');
                Route::post('/add', [TopicContentController::class, 'saveTopicContentStructure'])->middleware('permission:topic-content.update');
                Route::post('/sync', [TopicContentController::class, 'syncTopicContentStructures'])->middleware('permission:topic-content.update');
                Route::delete('/delete/{id}', [TopicContentController::class, 'deleteTopicContentStructure'])->middleware('permission:topic-content.update');
            });
        });

        Route::prefix('question')->group(function () {
            Route::post('/generate', [AiQuestionGenerationController::class, 'generate'])->middleware(['permission:questions.generate', 'throttle:5,1']);
            Route::get('/generations/{id}', [AiQuestionGenerationController::class, 'show'])->whereNumber('id')->middleware('permission:questions.generate');
            Route::post('/generations/{id}/update', [AiQuestionGenerationController::class, 'update'])->whereNumber('id')->middleware('permission:questions.generate');
            Route::post('/generations/{id}/save', [AiQuestionGenerationController::class, 'save'])->whereNumber('id')->middleware('permission:questions.create');
            Route::get('/generations/{id}/sources/{sourceId}', [AiQuestionGenerationController::class, 'source'])->whereNumber('id')->where('sourceId', 'source-[0-9]+')->middleware('permission:questions.generate');
            Route::post('/generations/{id}/diagram-preview', [AiQuestionGenerationController::class, 'previewDiagram'])->whereNumber('id')->middleware(['permission:questions.generate', 'throttle:30,1']);
            Route::post('/generate-explanation', [QuestionExplanationController::class, 'generate'])
                ->middleware(['permission:questions.view', 'permission:questions.generate-explanation', 'throttle:10,1']);
            Route::post('/save-explanation', [QuestionExplanationController::class, 'save'])->middleware('permission:questions.update');
            Route::prefix('bulk-explanations')->group(function () {
                Route::post('/preview', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'preview'])
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation']);
                Route::post('/batches', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'createBatch'])
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation', 'throttle:10,1']);
                Route::get('/batches', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'index'])
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation']);
                Route::get('/batches/{batch}', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'show'])
                    ->whereNumber('batch')
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation']);
                Route::get('/batches/{batch}/items', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'items'])
                    ->whereNumber('batch')
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation']);
                Route::post('/batches/{batch}/apply', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'apply'])
                    ->whereNumber('batch')
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation', 'permission:questions.update']);
                Route::post('/batches/{batch}/retry-failed', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'retryFailed'])
                    ->whereNumber('batch')
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation']);
                Route::post('/batches/{batch}/cancel', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'cancel'])
                    ->whereNumber('batch')
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation']);
                Route::post('/batches/{batch}/reconcile', [\App\Http\Controllers\BulkQuestionExplanationController::class, 'reconcile'])
                    ->whereNumber('batch')
                    ->middleware(['permission:questions.view', 'permission:questions.bulk-generate-explanation']);
            });
            Route::post('/export', [QuestionsController::class, 'exportQuestions'])->middleware(['permission:questions.report.view', 'permission:questions.report.export']);
            Route::post('/filter', [QuestionsController::class, 'getQuestionsByFilters'])->middleware('permission:questions.view');
            Route::post('/detail', [QuestionsController::class, 'getQuestionDataById'])->middleware('permission:questions.view');
            Route::post('/save', [QuestionsController::class, 'saveQuestion'])->middleware('permission:questions.create');
            Route::post('/bulk-import', [QuestionsController::class, 'bulkImportQuestions'])->middleware('permission:questions.create');
            Route::post('/rollback-import', [QuestionsController::class, 'rollbackImport'])->middleware('permission:questions.create');
            Route::post('/bulk-delete-preview', [QuestionsController::class, 'previewBulkDeleteQuestions'])->middleware('permission:questions.update');
            Route::post('/bulk-delete', [QuestionsController::class, 'bulkDeleteQuestions'])->middleware('permission:questions.update');
            Route::post('/validate-import-package', [QuestionsController::class, 'validateImportPackage'])->middleware('permission:questions.create');
            Route::post('/update', [QuestionsController::class, 'updateQuestion'])->middleware('permission:questions.update');
            Route::post('/activate', [QuestionsController::class, 'activateQuestion'])->middleware('permission:questions.activate');
            Route::delete('/delete/{id}', [QuestionsController::class, 'deleteQuestion'])->whereNumber('id')->middleware('permission:questions.update');
            Route::delete('/{id}', [QuestionsController::class, 'deleteQuestion'])->whereNumber('id')->middleware('permission:questions.update');
            Route::post('/scenario-groups', [QuestionsController::class, 'getQuestionScenarioGroups'])->middleware('permission:questions.view');
            Route::post('/scenario-groups/detail', [QuestionsController::class, 'getQuestionScenarioGroupById'])->middleware('permission:questions.view');
            Route::post('/scenario-groups/save', [QuestionsController::class, 'saveQuestionScenarioGroup'])->middleware('permission:questions.create');
            Route::post('/scenario-groups/update/{id}', [QuestionsController::class, 'updateQuestionScenarioGroup'])->middleware('permission:questions.update');
            Route::post('/scenario-groups/activate', [QuestionsController::class, 'activateQuestionScenarioGroup'])->middleware('permission:questions.activate');
        });

        Route::prefix('tutorials')->group(function () {
            Route::get('/', [TutorialController::class, 'index'])->middleware('permission:tutorials.view');
            Route::get('/{id}', [TutorialController::class, 'show'])->whereNumber('id')->middleware('permission:tutorials.view');
            Route::post('/', [TutorialController::class, 'store'])->middleware('permission:tutorials.create');
            Route::put('/{id}', [TutorialController::class, 'update'])->whereNumber('id')->middleware('permission:tutorials.update');
            Route::patch('/{id}/publish', [TutorialController::class, 'togglePublish'])->whereNumber('id')->middleware('permission:tutorials.publish');
            Route::patch('/{id}/featured', [TutorialController::class, 'toggleFeatured'])->whereNumber('id')->middleware('permission:tutorials.update');
            Route::patch('/{id}/order', [TutorialController::class, 'updateOrder'])->whereNumber('id')->middleware('permission:tutorials.update');
            Route::delete('/{id}', [TutorialController::class, 'destroy'])->whereNumber('id')->middleware('permission:tutorials.delete');
        });

        Route::prefix('social-studio')->group(function () {
            Route::get('/posts', [\App\Http\Controllers\SocialMediaStudioController::class, 'index'])->middleware('permission:social-studio.view');
            Route::get('/posts/{id}', [\App\Http\Controllers\SocialMediaStudioController::class, 'show'])->whereNumber('id')->middleware('permission:social-studio.view');
            Route::post('/posts', [\App\Http\Controllers\SocialMediaStudioController::class, 'store'])->middleware('permission:social-studio.create');
            Route::put('/posts/{id}', [\App\Http\Controllers\SocialMediaStudioController::class, 'update'])->whereNumber('id')->middleware('permission:social-studio.update');
            Route::post('/posts/{id}/submit', [\App\Http\Controllers\SocialMediaStudioController::class, 'submitForApproval'])->whereNumber('id')->middleware('permission:social-studio.create,social-studio.update');
            Route::post('/posts/{id}/approve', [\App\Http\Controllers\SocialMediaStudioController::class, 'approve'])->whereNumber('id')->middleware('permission:social-studio.approve');
            Route::post('/posts/{id}/reject', [\App\Http\Controllers\SocialMediaStudioController::class, 'reject'])->whereNumber('id')->middleware('permission:social-studio.approve');
            Route::post('/posts/{id}/schedule', [\App\Http\Controllers\SocialMediaStudioController::class, 'schedule'])->whereNumber('id')->middleware('permission:social-studio.schedule,social-studio.publish');
            Route::post('/posts/{id}/reschedule', [\App\Http\Controllers\SocialMediaStudioController::class, 'reschedule'])->whereNumber('id')->middleware('permission:social-studio.schedule,social-studio.publish');
            Route::post('/posts/{id}/cancel', [\App\Http\Controllers\SocialMediaStudioController::class, 'cancel'])->whereNumber('id')->middleware('permission:social-studio.schedule,social-studio.publish');
            Route::post('/posts/{id}/publications/{publicationId}/retry', [\App\Http\Controllers\SocialMediaStudioController::class, 'retryPublication'])->whereNumber(['id', 'publicationId'])->middleware('permission:social-studio.publish,social-studio.schedule');
            Route::post('/posts/{id}/publications/{publicationId}/reconcile', [\App\Http\Controllers\SocialMediaStudioController::class, 'reconcilePublication'])->whereNumber(['id', 'publicationId'])->middleware('permission:social-studio.publish,social-studio.schedule');
            Route::get('/templates', [\App\Http\Controllers\SocialMediaStudioController::class, 'templates'])->middleware('permission:social-studio.view');
            Route::get('/templates/{id}', [\App\Http\Controllers\SocialMediaStudioController::class, 'showTemplate'])->whereNumber('id')->middleware('permission:social-studio.view');
            Route::post('/templates', [\App\Http\Controllers\SocialMediaStudioController::class, 'storeTemplate'])->middleware('permission:social-studio.create,social-studio.update');
            Route::put('/templates/{id}', [\App\Http\Controllers\SocialMediaStudioController::class, 'updateTemplate'])->whereNumber('id')->middleware('permission:social-studio.update,social-studio.create');
            Route::patch('/templates/{id}/toggle', [\App\Http\Controllers\SocialMediaStudioController::class, 'toggleTemplate'])->whereNumber('id')->middleware('permission:social-studio.update,social-studio.create');
            Route::get('/question-filters', [\App\Http\Controllers\SocialMediaStudioController::class, 'questionFilters'])->middleware('permission:social-studio.view');
            Route::get('/questions', [\App\Http\Controllers\SocialMediaStudioController::class, 'questions'])->middleware('permission:social-studio.view');
            Route::get('/questions/{id}', [\App\Http\Controllers\SocialMediaStudioController::class, 'showQuestion'])->whereNumber('id')->middleware('permission:social-studio.view');
            Route::post('/media/presign', [\App\Http\Controllers\SocialMediaStudioController::class, 'presignMedia'])->middleware('permission:social-studio.create,social-studio.update');
            Route::get('/media/image-proxy', [\App\Http\Controllers\SocialMediaStudioController::class, 'imageProxy'])->middleware('permission:social-studio.view');
            Route::get('/accounts', [\App\Http\Controllers\SocialMediaStudioController::class, 'accounts'])->middleware('permission:social-studio.view,social-studio.accounts.manage');
            Route::post('/accounts/meta/system-user/sync', [\App\Http\Controllers\SocialMediaStudioController::class, 'syncSystemUser'])->middleware('permission:social-studio.accounts.manage');
            Route::post('/accounts/meta/oauth/start', [\App\Http\Controllers\SocialMediaStudioController::class, 'startMetaOAuth'])->middleware('permission:social-studio.accounts.manage');
            Route::get('/accounts/meta/oauth/callback', [\App\Http\Controllers\SocialMediaStudioController::class, 'handleMetaOAuthCallback'])->middleware('permission:social-studio.accounts.manage');
            Route::get('/accounts/meta/oauth/sessions/{sessionId}', [\App\Http\Controllers\SocialMediaStudioController::class, 'getMetaOAuthSession'])->whereNumber('sessionId')->middleware('permission:social-studio.accounts.manage');
            Route::post('/accounts/meta/connect', [\App\Http\Controllers\SocialMediaStudioController::class, 'connectMetaAccounts'])->middleware('permission:social-studio.accounts.manage');
            Route::post('/accounts/{id}/verify', [\App\Http\Controllers\SocialMediaStudioController::class, 'verifyAccount'])->whereNumber('id')->middleware('permission:social-studio.accounts.manage');
            Route::post('/accounts/{id}/disconnect', [\App\Http\Controllers\SocialMediaStudioController::class, 'disconnectAccount'])->whereNumber('id')->middleware('permission:social-studio.accounts.manage');
        });

        Route::prefix('tutorial-categories')->group(function () {
            Route::get('/', [TutorialCategoryController::class, 'index'])->middleware('permission:tutorial-categories.view');
            Route::get('/active', [TutorialCategoryController::class, 'active'])->middleware('permission:tutorials.view,tutorial-categories.view');
            Route::post('/', [TutorialCategoryController::class, 'store'])->middleware('permission:tutorial-categories.create');
            Route::put('/{id}', [TutorialCategoryController::class, 'update'])->whereNumber('id')->middleware('permission:tutorial-categories.update');
            Route::patch('/{id}/status', [TutorialCategoryController::class, 'toggleStatus'])->whereNumber('id')->middleware('permission:tutorial-categories.update');
            Route::delete('/{id}', [TutorialCategoryController::class, 'destroy'])->whereNumber('id')->middleware('permission:tutorial-categories.delete');
        });

        Route::prefix('offered-classes')->group(function () {
            Route::get('/all', [OfferedClassesController::class, 'getAllOfferedClassesForAdmin'])->middleware('permission:offered-classes.view');
            Route::get('/active', [OfferedClassesController::class, 'getActiveOfferedClassesForAdmin'])->middleware('permission:offered-classes.view');
            Route::post('/add', [OfferedClassesController::class, 'saveOfferedClassForAdmin'])->middleware('permission:offered-classes.create');
            Route::post('/update/{id}', [OfferedClassesController::class, 'updateOfferedClassForAdmin'])->middleware('permission:offered-classes.update');
            Route::post('/activate', [OfferedClassesController::class, 'activateOfferedClassForAdmin'])->middleware('permission:offered-classes.activate');
        });
        Route::prefix('offered-programs')->group(function () {
            Route::get('/all', [OfferedProgramController::class, 'getAllOfferedProgramsForAdmin'])->middleware('permission:offered-programs.view');
            Route::get('/active', [OfferedProgramController::class, 'getActiveOfferedProgramsForAdmin'])->middleware('permission:offered-programs.view');
            Route::post('/add', [OfferedProgramController::class, 'saveOfferedProgramForAdmin'])->middleware('permission:offered-programs.create');
             Route::post('/update/{id}', [OfferedProgramController::class, 'updateOfferedProgramForAdmin'])->middleware('permission:offered-programs.update');
            // Route::post('/activate', [OfferedProgramController::class, 'activateOfferedProgramForAdmin']); 
        });

        Route::prefix('cities')->group(function () {
            Route::post('/add', [CityController::class, 'saveCity'])->middleware('permission:locations.cities.create');
            Route::get('/active', [CityController::class, 'getActiveCitiesForAdmin'])->middleware('permission:locations.cities.view');

        });

        Route::prefix('institutes')->group(function () {
            Route::get('/active/{city_id}', [InstituteController::class, 'getActiveInstituteByCityForAdmin'])->middleware('permission:institutes.view');
        });

        Route::prefix('heard-about')->group(function () {
            Route::get('/active', [HeardAboutController::class, 'getActiveHeardAboutForAdmin'])->middleware('permission:heard-about.view');
        });

        // Freemium Admin Management APIs
        Route::prefix('freemium')->group(function () {
            // Campaigns
            Route::prefix('campaigns')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumCampaignController::class, 'index'])->middleware('permission:freemium.view');
                Route::post('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumCampaignController::class, 'store'])->middleware('permission:freemium.create');
                Route::get('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumCampaignController::class, 'show'])->whereNumber('id')->middleware('permission:freemium.view');
                Route::put('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumCampaignController::class, 'update'])->whereNumber('id')->middleware('permission:freemium.update');
                Route::patch('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumCampaignController::class, 'update'])->whereNumber('id')->middleware('permission:freemium.update');
                Route::patch('/{id}/status', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumCampaignController::class, 'updateStatus'])->whereNumber('id')->middleware('permission:freemium.activate');
                Route::delete('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumCampaignController::class, 'destroy'])->whereNumber('id')->middleware('permission:freemium.delete');
            });

            // Access Rules
            Route::prefix('rules')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumRuleController::class, 'index'])->middleware('permission:freemium.view');
                Route::post('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumRuleController::class, 'store'])->middleware('permission:freemium.create');
                Route::get('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumRuleController::class, 'show'])->whereNumber('id')->middleware('permission:freemium.view');
                Route::put('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumRuleController::class, 'update'])->whereNumber('id')->middleware('permission:freemium.update');
                Route::patch('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumRuleController::class, 'update'])->whereNumber('id')->middleware('permission:freemium.update');
                Route::delete('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumRuleController::class, 'destroy'])->whereNumber('id')->middleware('permission:freemium.delete');
            });

            // Exam Quotas
            Route::prefix('quotas')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumQuotaController::class, 'index'])->middleware('permission:freemium.view');
                Route::post('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumQuotaController::class, 'store'])->middleware('permission:freemium.create');
                Route::get('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumQuotaController::class, 'show'])->whereNumber('id')->middleware('permission:freemium.view');
                Route::put('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumQuotaController::class, 'update'])->whereNumber('id')->middleware('permission:freemium.update');
                Route::patch('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumQuotaController::class, 'update'])->whereNumber('id')->middleware('permission:freemium.update');
                Route::delete('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumQuotaController::class, 'destroy'])->whereNumber('id')->middleware('permission:freemium.delete');
            });

            // Student Grants
            Route::prefix('grants')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumGrantController::class, 'index'])->middleware('permission:freemium.view');
                Route::post('/assign', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumGrantController::class, 'assign'])->middleware('permission:freemium.create');
                Route::get('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumGrantController::class, 'show'])->whereNumber('id')->middleware('permission:freemium.view');
                Route::post('/{id}/revoke', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumGrantController::class, 'revoke'])->whereNumber('id')->middleware('permission:freemium.update');
            });

            // Audit Logs (Read-only)
            Route::prefix('audit-logs')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumAuditController::class, 'index'])->middleware('permission:freemium.view');
                Route::get('/{id}', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumAuditController::class, 'show'])->whereNumber('id')->middleware('permission:freemium.view');
            });

            // Analytics
            Route::prefix('analytics')->group(function () {
                Route::get('/summary', [\App\Http\Controllers\Api\Admin\Freemium\AdminFreemiumAnalyticsController::class, 'summary'])->middleware('permission:freemium.analytics');
            });
        });
    });
});




Route::middleware(['auth:api'])->group(function () {

   
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('update-password', [AuthController::class, 'updatePassword']);
    Route::post('register', [AuthController::class, 'register']);

    Route::post('/add_class/{name}', [ClassesController::class, 'saveClass']);
    Route::post('/update_class', [ClassesController::class, 'editClass']);
    Route::post('/activate_class', [ClassesController::class, 'activateClass']);

    Route::get('/get_subjects', [SubjectsController::class, 'getSubjects']);
    Route::get('/get_all_subjects', [SubjectsController::class, 'getAllSubjects']);
    Route::post('/add_subject', [SubjectsController::class, 'saveSubject']);
    Route::post('/update_subject', [SubjectsController::class, 'editSubject']);
    Route::post('/activate_subject', [SubjectsController::class, 'activateSubject']);

    Route::get('/get_boards', [BoardsController::class, 'getBoards']);
Route::get('/get_all_boards', [BoardsController::class, 'getAllBoards']);
Route::post('/add_board', [BoardsController::class, 'saveBoard']);
Route::post('/update_board', [BoardsController::class, 'editBoard']);
Route::post('/activate_board', [BoardsController::class, 'activateBoard']);

Route::get('/exam_sessions', [ExamSessionController::class, 'getAllExamSessions']);
Route::get('/get_exam_sessions', [ExamSessionController::class, 'getExamSessions']);
Route::post('/add_exam_session', [ExamSessionController::class, 'saveSession']);
Route::post('/update_exam_session', [ExamSessionController::class, 'editSession']);
Route::post('/activate_exam_session', [ExamSessionController::class, 'activateSession']);

Route::get('/get_papers', [PapersController::class, 'getPastPapers']);
Route::post('/add_papers', [PapersController::class, 'savePastPapers']);
Route::post('/update_papers', [PapersController::class, 'updatePastPapers']);

Route::get('/get_all_books', [BooksController::class, 'getAllBooks']);
Route::get('/get_books', [BooksController::class, 'getBooks']);
Route::POST('/get_books_by_class_subject', [BooksController::class, 'getBooksByClassAndSubject']);
Route::post('/add_books', [BooksController::class, 'saveBook']);
Route::post('/update_books', [BooksController::class, 'editBook']);
Route::post('/activate_book', [BooksController::class, 'activateBook']);

Route::get('/get_all_units', [UnitsController::class, 'getAllUnits']);
Route::get('/get_units_of_book/{book_id}', [UnitsController::class, 'getUnitsOfBook']);
Route::POST('/get_units_by_book', [UnitsController::class, 'getUnitsByBook']);
Route::post('/add_units', [UnitsController::class, 'saveUnit']);
Route::post('/update_units', [UnitsController::class, 'editUnit']);
Route::post('/activate_unit', [UnitsController::class, 'activateUnit']);

Route::get('/get_all_topics', [TopicsController::class, 'getAllTopics']);
Route::POST('/get_topics_by_unit', [TopicsController::class, 'getTopicsByUnit']);
Route::post('/add_topics', [TopicsController::class, 'saveTopic']);
Route::post('/update_topics', [TopicsController::class, 'editTopic']);
Route::post('/activate_topic', [TopicsController::class, 'activateTopic']);

Route::post('/save-new-topic', [TopicsController::class, 'saveNewTopic']);
Route::get('/get-new-topics-by-unit/{unit_id}', [TopicsController::class, 'getNewTopicsByUnit']); 
Route::post('/update-new-topic', [TopicsController::class, 'updateNewTopic']);

Route::get('/get_all_slo_domains', [SloDomainController::class, 'getActiveDomains']);
Route::get('/get_all_slo_topics', [SloTopicController::class, 'getActiveTopics']);
Route::get('/get_slo_topics_by_unit/{unit_id}', [SloTopicController::class, 'getSloTopicsByUnit']);


Route::get('/get_all_question_types', [QuestionTypesController::class, 'getAllTypes']);
Route::get('/get_activate_question_types', [QuestionTypesController::class, 'getActivateQuestionTypes']);
Route::post('/add_question_types', [QuestionTypesController::class, 'saveType'])->middleware('permission:question-types.create');
Route::post('/update_question_type', [QuestionTypesController::class, 'editType'])->middleware('permission:question-types.update');
Route::post('/activate_question_type', [QuestionTypesController::class, 'activateType'])->middleware('permission:question-types.activate');

Route::get('/get_all_questions', [QuestionsController::class, 'getAllQuestions']);
Route::post('/get_questions_by_filters', [QuestionsController::class, 'getQuestionsByFilters']);
Route::post('/get_questions_by_topic', [QuestionsController::class, 'getQuestionsByTopic']);
Route::post('/get_questions_by_unit', [QuestionsController::class, 'getQuestionsByUnit']);
Route::post('/get_questions_by_book', [QuestionsController::class, 'getQuestionsByBook']);
Route::post('/get_questions_by_board', [QuestionsController::class, 'getQuestionsByBoard']);
Route::post('/get_question_data_by_id', [QuestionsController::class, 'getQuestionDataById']);
Route::post('/get_question_scenario_groups', [QuestionsController::class, 'getQuestionScenarioGroups']);
Route::post('/get_question_scenario_group_by_id', [QuestionsController::class, 'getQuestionScenarioGroupById']);
Route::post('/save_question_scenario_group', [QuestionsController::class, 'saveQuestionScenarioGroup'])->middleware('permission:questions.create');
Route::post('/update_question_scenario_group', [QuestionsController::class, 'updateQuestionScenarioGroup'])->middleware('permission:questions.update');
Route::post('/activate_question_scenario_group', [QuestionsController::class, 'activateQuestionScenarioGroup'])->middleware('permission:questions.activate');
Route::post('/save_question', [QuestionsController::class, 'saveQuestion'])->middleware('permission:questions.create');
Route::post('/save_repeat_question', [QuestionsController::class, 'repeatQuestion'])->middleware('permission:questions.create');
Route::post('/update_question', [QuestionsController::class, 'updateQuestion'])->middleware('permission:questions.update');
Route::post('/repeat_question', [QuestionsController::class, 'repeatQuestion'])->middleware('permission:questions.create');
Route::post('/activate_question', [QuestionsController::class, 'activateQuestion'])->middleware('permission:questions.activate');
Route::post('/get_board_questions_by_id', [QuestionsController::class, 'getBoardQuestionsByQuestion'])->middleware('permission:questions.view');
Route::post('/activate_board_question', [QuestionsController::class, 'activateBoardQuestion'])->middleware('permission:questions.activate');
Route::post('/update_board_question', [QuestionsController::class, 'updateBoardQuestion'])->middleware('permission:questions.update');


Route::post('/save_news', [NewsController::class, 'saveNews']);
Route::post('/update_news', [NewsController::class, 'editNews']);
Route::post('/activate_news', [NewsController::class, 'activateNews']);
Route::get('/get_all_news_archive', [NewsController::class, 'getActiveAllNewsArchive']);

Route::get('/get_all_news_categories', [NewsCategoryController::class, 'getAllNewsCategory']);
Route::post('/add_news_categories', [NewsCategoryController::class, 'saveCategory']);
Route::post('/update_news_categories', [NewsCategoryController::class, 'editCategory']);
Route::post('/activate_news_category', [NewsCategoryController::class, 'activateCategory']);
Route::get('/get_news_categories', [NewsCategoryController::class, 'getActiveNewsCategory']);


Route::post('/add_blogs', [BlogsController::class, 'saveBlogs']);
Route::post('/update_blogs', [BlogsController::class, 'editBlogs']);
Route::post('/activate_blogs', [BlogsController::class, 'activateBlogs']);
Route::get('/get_all_blogs_archive', [BlogsController::class, 'getActiveAllBlogsArchive']);

Route::get('/get_all_blogs_categories', [BlogsCategoryController::class, 'getAllBlogsCategory']);
Route::post('/add_blogs_categories', [BlogsCategoryController::class, 'saveCategory']);
Route::post('/update_blogs_categories', [BlogsCategoryController::class, 'editCategory']);
Route::post('/activate_blogs_category', [BlogsCategoryController::class, 'activateCategory']);
Route::get('/get_blogs_categories', [BlogsCategoryController::class, 'getActiveBlogsCategory']);

Route::post('/get_curriculum', [CurriculumBoardController::class, 'getCurriculumBoard']);

Route::post('/get_all_study_subjects', [StudyGroupController::class, 'getAllStudySubjects']);

Route::post('/save_offered_subjects', [StudyGroupController::class, 'saveOfferedSubjects']);
Route::post('/save_offered_subjects_group', [StudyGroupController::class, 'saveOfferedGroups']);

Route::post('/search_offered_subjects', [StudyGroupController::class, 'getSelectedOfferedSubjects']);
Route::post('/search_offered_groups', [StudyGroupController::class, 'getSelectedOfferedGroups']);

Route::post('/get-all-study-groups', [StudyGroupController::class, 'getAllStudyGroups']);

Route::post('/get_offered_subjects_by_class_curriculum', [StudyGroupController::class, 'getOfferedStudySubjectsByClassAndCurriculum']);

Route::post('/get_curriculum', [CurriculumBoardController::class, 'getCurriculumBoard']);

Route::post('/get-awaited-web-users', [UserProfileController::class, 'getAwaitedUsers']);
Route::post('/activate-awaited-web-users', [UserProfileController::class, 'activateAwaitedUser']);

Route::get('/get-all-study-plans', [StudyPlanController::class, 'getAllStudyPlans']);
Route::post('/save-study-plan', [StudyPlanController::class, 'saveStudyPlan']);
Route::post('/update-study-plan', [StudyPlanController::class, 'updateStudyPlan']);

Route::post('/save-study-session', [StudySessionController::class, 'saveSession']);
Route::get('/get-study-sessions-by-class-board/{class_id}/{curriculum_id}', [StudySessionController::class, 'getSessionsByClassAndBoard']);

Route::post('/save-topic-content', [TopicContentController::class, 'saveContent']);
Route::get('/get-all-topic-contents', [TopicContentController::class, 'getAllContents']);
Route::get('/get-topic-contents-by-topic/{topic_id}', [TopicContentController::class, 'getContentsByTopic']);
Route::post('/activate_topic_content', [TopicContentController::class, 'activateTopicContent']);

Route::get('/get-cognitive-domain', [CognitiveDomainController::class, 'getDomain']);

Route::post('save-province', [ProvinceController::class, 'saveProvince']);
Route::get('get-provinces', [ProvinceController::class, 'getProvinces']);

Route::post('save-division', [DivisionController::class, 'saveDivision']);
Route::get('get-divisions/{id}', [DivisionController::class, 'getDivisions']);

Route::post('save-district', [DistrictController::class, 'saveDistrict']);
Route::get('get-districts/{id}', [DistrictController::class, 'getDistricts']);

Route::post('save-city', [CityController::class, 'saveCity']);
Route::get('get-cities-by-district/{id}', [CityController::class, 'getCitiesByDistrict']);
Route::get('get-cities', [CityController::class, 'getAllCities']);

Route::post('save-institute', [InstituteController::class, 'saveInstitute']);
Route::post('update-institute', [InstituteController::class, 'updateInstitute']);
Route::get('get-institutes-by-city/{id}', [InstituteController::class, 'getInstitutesByCity']);

Route::post('create-web-user', [WebUserAuthController::class, 'saveUserDataByAdmin'])->middleware([LogAdminActivity::class, 'permission:web-users.create']);
Route::get('get-web-user-data', [WebUserAuthController::class, 'getUserDataByAdmin'])->middleware('permission:web-users.view');
Route::get('get-unverified-web-users', [WebUserAuthController::class, 'getUnVerifiedWebUsers'])->middleware('permission:web-users.view');
Route::post('update-web-user', [WebUserAuthController::class, 'updateUserDataByAdmin'])->middleware([LogAdminActivity::class, 'permission:web-users.update']);
Route::post('verified-web-user', [WebUserAuthController::class, 'verifiedUserByAdmin'])->middleware([LogAdminActivity::class, 'permission:web-users.verify']);

Route::post('get_study_plans', [StudyPlanController::class, 'getStudyPlansByClass']);
Route::post('get_study_groups', [StudyGroupController::class, 'getStudyGroups']);
Route::post('/activate-study-plan', [StudyPlanController::class, 'activateStudyPlan']);

//--------Model Paper -----------
Route::post('save_model_paper', [ModelPaperController::class, 'saveModelPaper']);
Route::post('get_model_paper_names', [ModelPaperController::class, 'getPaperNames']);
Route::post('save_model_paper_question', [ModelPaperController::class, 'saveModelPaperQuestion']);
Route::get('get_model_paper_units/{id}', [ModelPaperController::class, 'getPaperUnits']);
Route::post('save_model_paper_question_scheme', [ModelPaperController::class, 'saveQuestionScheme']);
Route::get('get_questions_for_update/{id}', [ModelPaperController::class, 'getQuestionsForUpdate']);

Route::post('activate_model_paper_question', [ModelPaperQuestionController::class, 'activateModelPaperQuestion']);
Route::post('update_model_paper_question', [ModelPaperQuestionController::class, 'updateModelPaperQuestion']);

    
});

Route::middleware(CheckFrontendApiKey::class)->group(function () {   
    Route::get('/get_all_active_news_title', [NewsController::class, 'getPaginatedNewsTitles']);
    Route::get('/get_detail_news_by_slug/{slug}', [NewsController::class, 'getNewsDetailBySlug']);
    Route::get('/get_board_data', [BoardsController::class, 'getBoardData']);
    Route::get('/get_past_papers_search_result', [BoardsController::class, 'searchResult']);
    Route::get('/get_past_paper_by_slug', [PapersController::class, 'getPastPaperBySlug']);
    Route::get('/tst-past-papers/search', [TstPastPaperController::class, 'searchActivePastPapers']);
    Route::get('/tst-past-papers/{slug}', [TstPastPaperController::class, 'getActivePastPaperBySlug']);


    Route::get('/get_all_unique_past_papers_slugs', [PapersController::class, 'getAllSlugs']);
    Route::get('/tst-past-papers-slugs', [TstPastPaperController::class, 'getAllActivePastPaperSlugs']);
    Route::get('/get_all_unique_news_slugs', [NewsController::class, 'getAllSlugs']);

    Route::prefix('news')->group(function () {
        Route::get('/breaking', [NewsController::class, 'getBreakingNews']);
        Route::get('/featured', [NewsController::class, 'getFeaturedNews']);
    });

    Route::post('/contact/inquiry', [ContactInquiryController::class, 'submit']);
    Route::get('/tutorials', [TutorialController::class, 'publicIndex']);
    

    //
});


Route::get('/classes', [ClassesController::class, 'getClasses']);
Route::post('/classes', [ClassesController::class, 'getClasses']);

Route::get('/subjects/{id}', [SubjectsController::class, 'getSubjectsByClass']);



Route::get('/boards/{id}/{subject_id}', [BoardsController::class, 'getBoardsByClass_Subjects']);




Route::get('/years/{id}/{subject_id}/{board_id}', [YearsController::class, 'getYearsByBoards_Class_Subjects']);

Route::get('/papers/{id}/{subject_id}/{board_id}/{year}', [PapersController::class, 'getPapersByYears_Boards_Class_Subjects']);


Route::get('/get_all_news', [NewsController::class, 'getAllNews']);
//Route::get('/get_all_active_news_title', [NewsController::class, 'getActiveNewsTitle']);
Route::get('/get_top_active_news_title', [NewsController::class, 'getActiveTopNewsTitle']);
Route::get('/get_news_content/{id}', [NewsController::class, 'getNewsContentById']);
Route::get('/get_news_content_by_slug/{slug}', [NewsController::class, 'getNewsContentBySlug']);

Route::get('/get_all_blogs', [BlogsController::class, 'getAllBlogs']);
Route::get('/get_top_active_blog_title', [BlogsController::class, 'getActiveTopBlogTitle']);
Route::get('/get_blogs_content_by_slug/{slug}', [BlogsController::class, 'getBlogsContentBySlug']);


Route::get('/get_test', [QuestionsController::class, 'getTest'])->middleware('permission:questions.view');
Route::post('/save_test', [QuestionsController::class, 'saveTest'])->middleware('permission:questions.create');
