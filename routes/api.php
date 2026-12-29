<?php

use App\Http\Controllers\Api\V1\ActionController;
use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CorrespondenceController;
use App\Http\Controllers\Api\V1\FollowUpController;
use App\Http\Controllers\Api\V1\InfoController;
use App\Http\Controllers\Api\V1\LetterController;
use App\Http\Controllers\Api\V1\MeetingController;
use App\Http\Controllers\Api\V1\OptionsController;
use App\Http\Controllers\Api\V1\PartyController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\QueueController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SnippetController;
use App\Http\Controllers\Api\V1\StepController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\UpdatePasswordController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VacationController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('auth/login', [AuthController::class, 'login']);

    // Named route the auth middleware redirects guests to for non-JSON
    // requests (e.g. a copied download link opened in a browser without
    // a session): bounce to the SPA login page instead of erroring.
    Route::get('login', function () {
        return redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/login');
    })->name('login');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/switch-party', [AuthController::class, 'switchParty']);
        Route::post('auth/impersonate', [AuthController::class, 'impersonate']);
        Route::post('auth/stop-impersonating', [AuthController::class, 'stopImpersonating']);
        Route::get('auth/me', [AuthController::class, 'me']);

        Route::patch('auth/me', [AuthController::class, 'updateProfile']);
        Route::put('auth/password', UpdatePasswordController::class);

        Route::get('options/permissions', [OptionsController::class, 'permissions']);
        Route::get('options/projects', [OptionsController::class, 'projects']);
        Route::get('options/parties', [OptionsController::class, 'parties']);
        Route::get('options/tags', [OptionsController::class, 'tags']);
        Route::get('options/users', [OptionsController::class, 'users']);
        Route::get('options/correspondences', [OptionsController::class, 'correspondences']);

        Route::apiResource('projects', ProjectController::class)->except('show');
        Route::put('projects/{project}/toggle-active', [ProjectController::class, 'toggleActive']);

        Route::apiResource('tags', TagController::class)->except('show');
        Route::put('tags/{tag}/toggle-active', [TagController::class, 'toggleActive']);

        Route::apiResource('parties', PartyController::class)->except('show');
        Route::put('parties/{party}/toggle-active', [PartyController::class, 'toggleActive']);

        Route::put('users/{user}/projects', [UserController::class, 'updateProjects']);
        Route::put('users/{user}/permissions', [UserController::class, 'updatePermissions']);
        Route::apiResource('users', UserController::class)->except('show');
        Route::put('users/{user}/toggle-active', [UserController::class, 'toggleActive']);

        Route::get('follow-ups/users', [FollowUpController::class, 'users']);
        Route::get('follow-ups', [FollowUpController::class, 'index']);

        Route::apiResource('correspondences', CorrespondenceController::class);
        Route::put('correspondences/{correspondence}/relations', [CorrespondenceController::class, 'updateRelations']);
        Route::post('correspondences/{correspondence}/parents', [CorrespondenceController::class, 'attachParent']);
        Route::delete('correspondences/{correspondence}/parents/{parent}', [CorrespondenceController::class, 'detachParent']);

        Route::put('correspondences/{correspondence}/steps/{step}/toggle-completed', [StepController::class, 'toggleCompleted']);
        Route::post('correspondences/{correspondence}/steps/reorder', [StepController::class, 'reorderSteps']);
        Route::apiResource('correspondences.steps', StepController::class)->except('show')->scoped();

        Route::post('correspondences/{correspondence}/attachments/uploads', [AttachmentController::class, 'initiateUpload']);
        Route::get('correspondences/{correspondence}/attachments/uploads/{attachment}/parts', [AttachmentController::class, 'uploadPartUrls'])->scopeBindings();
        Route::get('correspondences/{correspondence}/attachments/uploads/{attachment}/uploaded-parts', [AttachmentController::class, 'uploadedParts'])->scopeBindings();
        Route::post('correspondences/{correspondence}/attachments/uploads/{attachment}/temp-chunk', [AttachmentController::class, 'uploadTempChunk'])->scopeBindings();
        Route::get('correspondences/{correspondence}/attachments/uploads/{attachment}/temp-status', [AttachmentController::class, 'tempStatus'])->scopeBindings();
        Route::post('correspondences/{correspondence}/attachments/uploads/{attachment}/temp-complete', [AttachmentController::class, 'completeTempHandoff'])->scopeBindings();
        Route::post('correspondences/{correspondence}/attachments/uploads/{attachment}/complete', [AttachmentController::class, 'completeUpload'])->scopeBindings();
        Route::delete('correspondences/{correspondence}/attachments/uploads/{attachment}', [AttachmentController::class, 'abortUpload'])->scopeBindings();
        Route::get('correspondences/{correspondence}/attachments/{attachment}/download', [AttachmentController::class, 'download'])->scopeBindings();
        Route::apiResource('correspondences.attachments', AttachmentController::class)->except(['show', 'store'])->scoped();

        Route::post('letters/{letter}/duplicate', [LetterController::class, 'duplicate']);
        Route::apiResource('letters', LetterController::class);

        Route::apiResource('vacations', VacationController::class)->except('show');

        Route::get('meetings/locations', [OptionsController::class, 'meetingLocations']);
        Route::apiResource('meetings', MeetingController::class)->except('show');

        Route::apiResource('projects.infos', InfoController::class)->except('show')->scoped();

        Route::apiResource('projects.actions', ActionController::class)->except('show')->scoped();

        Route::apiResource('snippets', SnippetController::class)->except('show');

        Route::get('reports', [ReportController::class, 'index']);

        Route::get('queue/status', [QueueController::class, 'status']);
        Route::post('queue/start', [QueueController::class, 'start']);
        Route::post('queue/stop', [QueueController::class, 'stop']);
        Route::post('queue/flush-failed', [QueueController::class, 'flushFailed']);
        Route::post('queue/kill/{pid}', [QueueController::class, 'killWorker']);
        Route::post('queue/restart', [QueueController::class, 'restart']);
        Route::post('queue/restart-stuck', [QueueController::class, 'restartStuck']);
        Route::post('queue/attachments/reset-stuck', [QueueController::class, 'resetStuckAttachments']);
        Route::post('queue/attachments/{attachment}/restart', [QueueController::class, 'restartAttachment']);
        Route::get('queue/workers', [QueueController::class, 'listWorkers']);
    });
});
