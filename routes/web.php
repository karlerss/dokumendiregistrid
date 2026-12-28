<?php

use App\Http\Controllers\DocumentAdminController;
use App\Http\Controllers\FileSessionController;
use App\Http\Controllers\MainController;
use App\Http\Controllers\PiiController;
use App\Http\Controllers\PipelineMonitorController;
use App\Http\Controllers\PortalAccessController;
use App\Http\Controllers\RecheckController;
use App\Http\Controllers\ReviewOriginalController;
use App\Http\Controllers\ReviewPublicationController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SitemapsController;
use App\Http\Controllers\TakedownController;
use Illuminate\Support\Facades\Route;

Route::get('/', [MainController::class, 'index']);
Route::get('/dokumendid/{document}/{slug?}', [MainController::class, 'show'])->name('document');
Route::get('/toimikud/{slug}', [MainController::class, 'dossier'])->name('dossier');
Route::get('/arhiiv', [MainController::class, 'archive'])->name('archive');
Route::get('/arhiiv/{orgSlug}', [MainController::class, 'archiveOrg'])->name('archiveOrg');
Route::get('/arhiiv/{orgSlug}/{year}', [MainController::class, 'archiveYear'])->name('archiveYear');
Route::get('/arhiiv/{orgSlug}/{year}/{month}', [MainController::class, 'archiveMonth'])->name('archiveMonth');
Route::get('/projektist', [MainController::class, 'about'])->name('about');

Route::middleware('can:submit-takedowns')->group(function () {
    Route::post('/dokumendid/{document}/eemaldamistaotlus', [TakedownController::class, 'store'])->name('takedowns.store');
    Route::post('/eemaldamistaotlus/{takedownRequest}/kinnita', [TakedownController::class, 'verify'])->name('takedowns.verify');
    Route::post('/eemaldamistaotlus/{takedownRequest}/saada-uuesti', [TakedownController::class, 'resend'])->name('takedowns.resend');
});

Route::get('/eemaldamistaotlus/{takedownRequest}', [TakedownController::class, 'track'])->name('takedowns.track')->can('track-takedowns');

Route::middleware('can:view-compliance')->group(function () {
    Route::get('/dokumendid/{document}/originaalid/{revision}/{file}', ReviewOriginalController::class)
        ->whereNumber('revision')->where('file', '-[1-9][0-9]*')->name('document.original');
    Route::get('/dokumendid/{document}/failid/{file}/{version}', ReviewPublicationController::class)
        ->whereNumber('document')->where('file', '-?[1-9][0-9]*')->where('version', '[a-f0-9]{64}')->name('document.publication');

    Route::get('/haldus/eemaldamistaotlused', [TakedownController::class, 'index'])->name('takedowns.index');
    Route::get('/haldus/eemaldamistaotlused/{takedownRequest}', [TakedownController::class, 'show'])->name('takedowns.show');

    Route::get('/haldus/kontroll', [RecheckController::class, 'index'])->name('recheck.index');
    Route::get('/haldus/torustik', PipelineMonitorController::class)->name('pipeline.index');

    Route::get('/haldus/isikuandmed', [PiiController::class, 'index'])->name('pii.index');
    Route::get('/haldus/isikuandmed/{document}', [PiiController::class, 'show'])->name('pii.show');
});

Route::middleware('can:manage-portal')->group(function () {
    Route::post('/documents/{document}/summarize', [MainController::class, 'summarize'])->name('summarize');
    Route::delete('/dokumendid/{document}', [MainController::class, 'destroy'])->name('document.destroy');
    Route::post('/dokumendid/{document}/reindex', [MainController::class, 'reindex'])->name('document.reindex');
    Route::delete('/files/{file}', [MainController::class, 'deleteFile'])->name('file.destroy');
    Route::post('/files/{file}/replace', [MainController::class, 'replaceFile'])->name('file.replace');

    Route::post('/dokumendid/{document}/otsus', [DocumentAdminController::class, 'decide'])->name('document.decide');

    Route::post('/haldus/eemaldamistaotlused/{takedownRequest}/rahulda', [TakedownController::class, 'accept'])->name('takedowns.accept');
    Route::post('/haldus/eemaldamistaotlused/{takedownRequest}/keeldu', [TakedownController::class, 'deny'])->name('takedowns.deny');

    Route::post('/haldus/kontroll/{change}/kinnita', [RecheckController::class, 'acknowledge'])->name('recheck.acknowledge');
    Route::post('/haldus/kontroll/{change}/peida', [RecheckController::class, 'hide'])->name('recheck.hide');
    Route::post('/haldus/kontroll/{change}/naita', [RecheckController::class, 'unhide'])->name('recheck.unhide');
    Route::post('/haldus/kontroll/{change}/kustuta-failid', [RecheckController::class, 'deleteFiles'])->name('recheck.deleteFiles');
    Route::post('/haldus/kontroll/{change}/lae-uuesti', [RecheckController::class, 'refetch'])->name('recheck.refetch');
    Route::post('/haldus/kontroll/{change}/ignoreeri', [RecheckController::class, 'ignore'])->name('recheck.ignore');
    Route::post('/haldus/kontroll/kinnita-koik', [RecheckController::class, 'acknowledgeAll'])->name('recheck.acknowledgeAll');

    Route::post('/haldus/isikuandmed/redigeeri-koik', [PiiController::class, 'redactAll'])->name('pii.redactAll');
    Route::post('/haldus/isikuandmed/redigeeri-filtreeritud', [PiiController::class, 'redactFiltered'])->name('pii.redactFiltered');
    Route::post('/haldus/isikuandmed/eemalda-vead', [PiiController::class, 'removeFailed'])->name('pii.removeFailed');
    Route::post('/haldus/isikuandmed/{document}/ekstrakti', [PiiController::class, 'extract'])->name('pii.extract');
    Route::post('/haldus/isikuandmed/{document}/redigeeri', [PiiController::class, 'redact'])->name('pii.redact');
    Route::post('/haldus/isikuandmed/{document}/peida', [PiiController::class, 'hide'])->name('pii.hide');
    Route::post('/haldus/isikuandmed/{document}/naita', [PiiController::class, 'unhide'])->name('pii.unhide');
    Route::post('/haldus/isikuandmed/subjekt/{subject}', [PiiController::class, 'override'])->name('pii.override');
    Route::post('/haldus/isikuandmed/ekstraktsioon/{extraction}/uuesti', [PiiController::class, 'retry'])->name('pii.retry');
    Route::post('/haldus/isikuandmed/ekstraktsioon/{extraction}/asi', [PiiController::class, 'matterOverride'])->name('pii.matterOverride');
    Route::post('/haldus/isikuandmed/hinnang/{assessment}/labivaadatud', [PiiController::class, 'acknowledge'])->name('pii.acknowledge');
    Route::post('/haldus/isikuandmed/redigeerimine/{redaction}/taasta', [PiiController::class, 'revert'])->name('pii.revert');
    Route::post('/haldus/isikuandmed/redigeerimine/{redaction}/failid-uuesti', [PiiController::class, 'retryFiles'])->name('pii.retryFiles');

    Route::get('/haldus/juurdepaas', [PortalAccessController::class, 'show'])->name('portal.access');
    Route::post('/haldus/juurdepaas', [PortalAccessController::class, 'update'])->name('portal.update');
});

Route::post('/_file-grant', [FileSessionController::class, 'grant'])->can('access-portal');
Route::match(['GET', 'POST'], '/_file-session', [FileSessionController::class, 'verify'])->withoutMiddleware('web');

Route::view('login', 'login')->middleware('guest')->name('login');
Route::post('login', [SessionController::class, 'store'])->middleware(['guest', 'throttle:login'])->name('login.submit');
Route::post('logout', [SessionController::class, 'destroy'])->name('logout');

Route::get('sitemap.xml', [SitemapsController::class, 'index'])->name('sitemap');
Route::get('sitemap-pages.xml', [SitemapsController::class, 'pages'])->name('sitemap');
Route::get('sitemaps/{orgSlug}/{year}.xml', [SitemapsController::class, 'orgSitemap'])->name('sitemap.org');

Route::fallback(fn () => abort(404));
