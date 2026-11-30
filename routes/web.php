<?php

use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PublicSiteController;
use App\Http\Controllers\WebsiteSectionController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ProjectController::class, 'index'])->name('projects.index');
Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
Route::post('/projects/{project}/sources', [ProjectController::class, 'addSources'])->name('projects.sources.store');
Route::post('/projects/{project}/clarifications/{clarification}/resolve', [ProjectController::class, 'resolveClarification'])->name('projects.clarifications.resolve');
Route::post('/projects/{project}/regenerate', [ProjectController::class, 'regenerateAll'])->name('projects.regenerate');
Route::patch('/projects/{project}/theme', [ProjectController::class, 'updateTheme'])->name('projects.theme.update');
Route::post('/projects/{project}/publish', [ProjectController::class, 'publish'])->name('projects.publish');
Route::post('/projects/{project}/unpublish', [ProjectController::class, 'unpublish'])->name('projects.unpublish');
Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');

// Section editing, AI section regeneration, revisions, and media management
Route::patch('/projects/{project}/sections/{section}', [WebsiteSectionController::class, 'update'])->name('projects.sections.update');
Route::post('/projects/{project}/sections/reorder', [WebsiteSectionController::class, 'reorder'])->name('projects.sections.reorder');
Route::post('/projects/{project}/sections/{section}/regenerate', [WebsiteSectionController::class, 'regenerate'])->name('projects.sections.regenerate');
Route::post('/projects/{project}/sections/{section}/revert/{revision}', [WebsiteSectionController::class, 'revert'])->name('projects.sections.revert');

Route::post('/projects/{project}/media', [WebsiteSectionController::class, 'uploadMedia'])->name('projects.media.store');
Route::patch('/projects/{project}/media/{asset}', [WebsiteSectionController::class, 'updateMedia'])->name('projects.media.update');
Route::delete('/projects/{project}/media/{asset}', [WebsiteSectionController::class, 'deleteMedia'])->name('projects.media.destroy');

// Live draft preview & published public website URL
Route::get('/projects/{project}/preview', [PublicSiteController::class, 'preview'])->name('projects.preview');
Route::get('/s/{slug}', [PublicSiteController::class, 'show'])->name('public.site.show');
