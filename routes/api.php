<?php

use App\Http\Controllers\Account\NotificationController;
use App\Http\Controllers\Account\ProfileController;
use App\Http\Controllers\Auth\AdminPasswordAuthController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminModerationController;
use App\Http\Controllers\Admin\AdminProjectController;
use App\Http\Controllers\Catalog\ChecklistController;
use App\Http\Controllers\Catalog\ClaimController;
use App\Http\Controllers\Catalog\FollowController;
use App\Http\Controllers\Catalog\IssueController;
use App\Http\Controllers\Catalog\ProjectController;
use App\Http\Controllers\Community\BoardController;
use App\Http\Controllers\Community\ForumController;
use App\Http\Controllers\GitHub\WebhookController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Learning\LearningController;
use App\Http\Controllers\Maintainer\MaintainerController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\Moderation\ReportController;
use App\Http\Controllers\Portfolio\PortfolioController;
use App\Http\Controllers\Portfolio\TestimonialController;
use App\Http\Middleware\VerifyGitHubSignature;
use App\Http\Middleware\SetLocalFrontendSessionCookiePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Semua path di sini otomatis berawalan /api/v1 (lihat bootstrap/app.php).

Route::get('health', HealthController::class)->withoutMiddleware('throttle:api');
Route::get('csrf-token', function (Request $request) {
    abort_unless(SetLocalFrontendSessionCookiePolicy::isLocalFrontendRequest($request), 404);

    return response()->json(['token' => $request->session()->token()])
        ->header('Cache-Control', 'no-store, private');
})->middleware('throttle:auth');

Route::post('webhooks/github', WebhookController::class)
    ->withoutMiddleware('throttle:api')
    ->middleware(['throttle:webhook', VerifyGitHubSignature::class]);
Route::post('admin/login', [AdminPasswordAuthController::class, 'store'])->middleware('throttle:auth');

// ---------- Publik ----------
Route::get('filters', [ProjectController::class, 'filters']);
Route::get('projects', [ProjectController::class, 'index']);
Route::middleware('project.active')->group(function () {
    Route::get('projects/{project}', [ProjectController::class, 'show']);
    Route::get('projects/{project}/issues', [ProjectController::class, 'issues']);
    Route::get('projects/{project}/metrics', [MetricsController::class, 'project']);
    Route::get('projects/{project}/threads', [ForumController::class, 'index']);
});
Route::get('threads/{thread}', [ForumController::class, 'show']);
Route::get('issues/{issue}', [IssueController::class, 'show']);
Route::get('users/{login}/portfolio', [PortfolioController::class, 'show']);
Route::get('users/{login}/activity', [MetricsController::class, 'user']);
Route::get('metrics', [MetricsController::class, 'platform']);
Route::get('templates', [ReportController::class, 'templates']);
Route::get('learning/modules', [LearningController::class, 'index']);
Route::get('learning/modules/{module}', [LearningController::class, 'show']);

// ---------- Butuh login ----------
Route::middleware(['auth:sanctum', 'account.active', 'admin.password'])->group(function () {
    Route::get('me', [ProfileController::class, 'show']);
    Route::patch('me', [ProfileController::class, 'update']);
    Route::delete('me', [ProfileController::class, 'destroy'])->middleware('throttle:auth');
    Route::get('me/export', [ProfileController::class, 'export'])->middleware('throttle:auth');
    Route::get('me/github', [ProfileController::class, 'github']);
    Route::get('me/claims', [ClaimController::class, 'index']);
    Route::get('me/follows', [FollowController::class, 'index']);
    Route::get('me/pull-requests', [PortfolioController::class, 'mine']);
    Route::patch('me/pull-requests/{pullRequest}', [PortfolioController::class, 'updatePullRequest']);
    Route::patch('me/testimonials/{testimonial}', [TestimonialController::class, 'update']);
    Route::get('me/notifications', [NotificationController::class, 'index']);
    Route::post('me/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('me/notifications/{notification}/read', [NotificationController::class, 'read']);
    Route::get('me/learning', [LearningController::class, 'progress']);

    // ---------- Butuh onboarding ----------
    Route::middleware('onboarded')->group(function () {
        // User mendaftarkan project: repo dibuat otomatis di akun GitHub-nya (nonaktif sampai admin mengaktifkan).
        Route::post('projects', [ProjectController::class, 'store'])->middleware('throttle:post');
        Route::post('projects/{project}/check-repo', [ProjectController::class, 'checkRepo'])->middleware('throttle:post');
        Route::get('me/recommended-issues', [IssueController::class, 'recommended']);
        Route::post('issues/{issue}/claim', [ClaimController::class, 'store'])->middleware('throttle:claim');
        Route::delete('issues/{issue}/claim', [ClaimController::class, 'destroy']);

        Route::middleware('project.active')->group(function () {
            Route::put('projects/{project}/follow', [FollowController::class, 'store']);
            Route::delete('projects/{project}/follow', [FollowController::class, 'destroy']);
            Route::get('projects/{project}/checklist', [ChecklistController::class, 'show']);
            Route::put('projects/{project}/checklist', [ChecklistController::class, 'update']);
            Route::post('projects/{project}/threads', [ForumController::class, 'store'])->middleware('throttle:post');
            Route::get('projects/{project}/board', [BoardController::class, 'index']);
            Route::post('projects/{project}/tasks', [BoardController::class, 'store']);
        });

        Route::patch('tasks/{task}', [BoardController::class, 'update']);
        Route::delete('tasks/{task}', [BoardController::class, 'destroy']);
        Route::post('threads/{thread}/replies', [ForumController::class, 'reply'])->middleware('throttle:post');
        Route::patch('threads/{thread}', [ForumController::class, 'update']);
        Route::delete('threads/{thread}', [ForumController::class, 'destroy']);
        Route::delete('replies/{reply}', [ForumController::class, 'destroyReply']);
        Route::post('reports', [ReportController::class, 'store'])->middleware('throttle:post');
        Route::post('project-proposals', [ReportController::class, 'propose'])->middleware('throttle:post');
        Route::post('users/{login}/testimonials', [TestimonialController::class, 'store'])->middleware('throttle:post');
        Route::put('me/learning/{module}', [LearningController::class, 'complete']);
    });

    // ---------- Maintainer (hak diperiksa per project di controller) ----------
    Route::prefix('maintainer')->group(function () {
        Route::get('pull-requests', [MaintainerController::class, 'pullRequests']);
        Route::post('pull-requests/{pullRequest}/verification', [MaintainerController::class, 'verify']);
        Route::patch('projects/{project}', [MaintainerController::class, 'updateProject']);
        Route::put('projects/{project}/members', [MaintainerController::class, 'members']);
        Route::post('projects/{project}/sync', [MaintainerController::class, 'sync'])->middleware('throttle:auth');
    });

    // ---------- Admin ----------
    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('dashboard', AdminDashboardController::class);
        Route::get('users', [AdminModerationController::class, 'users']);
        Route::get('projects', [AdminProjectController::class, 'index']);
        Route::post('projects', [AdminProjectController::class, 'store']);
        Route::patch('projects/{project}', [AdminProjectController::class, 'update']);
        Route::put('projects/{project}/maintainers', [AdminProjectController::class, 'maintainers']);
        Route::get('project-proposals', [AdminProjectController::class, 'proposals']);
        Route::patch('project-proposals/{proposal}', [AdminProjectController::class, 'decide']);
        Route::get('reports', [AdminModerationController::class, 'reports']);
        Route::patch('reports/{report}', [AdminModerationController::class, 'resolve']);
        Route::patch('users/{user}', [AdminModerationController::class, 'user']);
        Route::post('learning/modules', [LearningController::class, 'store']);
        Route::patch('learning/modules/{module}', [LearningController::class, 'update']);
    });
});
