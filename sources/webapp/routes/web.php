<?php

use App\Http\Controllers\Frontend\CommentariesController;
use App\Http\Controllers\Frontend\UsersController;
use App\Http\Middleware\Localization;
use App\Http\Middleware\SkipStaticCacheWithQuery;
use Statamic\StaticCaching\Middleware\Cache as StaticCache;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function () {
  return redirect('/de');
});

// author and editor detail views
Route::get('{locale}/{usersType}/{slug}', [UsersController::class, 'show'])
    ->whereIn('usersType', ['autoren', 'herausgeber'])
    ->middleware([StaticCache::class, SkipStaticCacheWithQuery::class, Localization::class]);

// legal domain PDF download
Route::get('{locale}/kommentierungen/{legalDomainSlug}/pdf', [CommentariesController::class, 'downloadLegalDomainPdf'])
    ->middleware(Localization::class);

// commentary revision detail view
// Static caching: these plain Laravel routes are not part of Statamic's
// "statamic.web" middleware group, so the cache middleware has to be added
// here. It must stay first so that it wraps the other middleware.
Route::get('{locale}/kommentierungen/{commentarySlug}/versions/{versionTimestamp}', [CommentariesController::class, 'show'])
    ->middleware([StaticCache::class, SkipStaticCacheWithQuery::class, Localization::class]);
// commentary detail view
Route::get('{locale}/kommentierungen/{commentarySlug}', [CommentariesController::class, 'show'])
    ->middleware([StaticCache::class, SkipStaticCacheWithQuery::class, Localization::class]);
// commentary PDF download
Route::get('{locale}/kommentierungen/{commentarySlug}/print', [CommentariesController::class, 'downloadPdf'])
    ->name('commentaries.print')
    ->middleware(Localization::class);
Route::get('{locale}/kommentierungen/{commentarySlug}/print-status', [CommentariesController::class, 'printStatus'])
    ->middleware(Localization::class);
// commentary print HTML preview (used to debug the PDF source markup)
Route::get('{locale}/kommentierungen/{commentarySlug}/print-preview', [CommentariesController::class, 'downloadPreview'])
    ->middleware(Localization::class);
// commentary revision comparison (previously published version – revision timestamp selected)
Route::get('{locale}/commentaries/{commentaryId}/revisions/{revisionTimestamp1}/compare/{revisionTimestamp2}/versions/{versionTimestamp}', [CommentariesController::class, 'compareRevisions'])
    ->middleware(Localization::class);
// commentary revision comparison (latest published version – no revision timestamp selected)
Route::get('{locale}/commentaries/{commentaryId}/revisions/{revisionTimestamp1}/compare/{revisionTimestamp2}', [CommentariesController::class, 'compareRevisions'])
    ->middleware(Localization::class);

Route::statamic('{locale}/search', 'search', [
  'title' => 'Search Results'
]);
