<?php

use App\Constants\AdminNavigation;
use App\Constants\Appearance;
use App\Constants\AdminUx;
use App\Constants\Analytics;
use App\Constants\ContentTypes;
use App\Constants\DocumentViewer;
use App\Constants\ErrorPages;
use App\Constants\Locales;
use App\Constants\Pages;
use App\Constants\Permissions;
use App\Constants\RateLimits;
use App\Constants\Roles;
use App\Constants\Search;
use App\Constants\Sections;
use App\Constants\Seo;
use App\Constants\ThemeSettings;
use App\Constants\TributeCards;
use App\Constants\WithheldMedia;
use App\Http\Controllers\AboutController;
use App\Http\Controllers\DocumentReaderController;
use App\Http\Controllers\DocumentStreamController;
use App\Http\Controllers\PublicationFileController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\AdminSearchController;
use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\PageErrorPreviewController;
use App\Http\Controllers\Admin\TwoFactorReminderController;
use App\Http\Controllers\AnalyticsCollectController;
use App\Http\Controllers\AwardController;
use App\Http\Controllers\ChatAttachmentController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ChatUploadController;
use App\Http\Controllers\CommentaryController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\CvController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\OtherItemController;
use App\Http\Controllers\PictureController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\PublicationController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StyleguideController;
use App\Http\Controllers\TeachingMaterialController;
use App\Http\Controllers\AppearancePreviewController;
use App\Http\Controllers\ThemeController;
use App\Http\Controllers\TributeController;
use App\Http\Controllers\WithheldMediaController;
use App\Http\Controllers\VideoController;
use App\Http\Middleware\EnsureSectionVisible;
use App\Http\Middleware\EnsureCommunityMember;
use App\Http\Middleware\EnsureLocalEnvironment;
use App\Livewire\Admin\Albums\Form as AlbumForm;
use App\Livewire\Admin\Albums\Index as AlbumIndex;
use App\Livewire\Admin\Awards\Form as AwardForm;
use App\Livewire\Admin\Awards\Index as AwardIndex;
use App\Livewire\Admin\Commentaries\Form as CommentaryForm;
use App\Livewire\Admin\Commentaries\Index as CommentaryIndex;
use App\Livewire\Admin\Community\Applications as CommunityApplications;
use App\Livewire\Admin\Community\Reports as ChatReports;
use App\Livewire\Admin\CvEntries\Form as CvEntryForm;
use App\Livewire\Admin\CvEntries\Index as CvEntryIndex;
use App\Livewire\Admin\Terms\Index as TermIndex;
use App\Livewire\Admin\Media\Library as MediaLibrary;
use App\Livewire\Admin\OtherItems\Form as OtherItemForm;
use App\Livewire\Admin\OtherItems\Index as OtherItemIndex;
use App\Livewire\Admin\Pages\Edit as PageEdit;
use App\Livewire\Admin\Pages\Index as PageIndex;
use App\Livewire\Admin\Profile\EditProfile;
use App\Livewire\Admin\Publications\Form as PublicationForm;
use App\Livewire\Admin\Publications\Index as PublicationIndex;
use App\Livewire\Admin\Settings\Appearance as AppearanceSettings;
use App\Livewire\Admin\Settings\SiteSettings;
use App\Livewire\Admin\TeachingMaterials\Form as TeachingMaterialForm;
use App\Livewire\Admin\TeachingMaterials\Index as TeachingMaterialIndex;
use App\Livewire\Admin\Tributes\Moderate as TributeModeration;
use App\Livewire\Admin\Users\Index as UserIndex;
use App\Livewire\Admin\Videos\Form as VideoForm;
use App\Livewire\Admin\Videos\Index as VideoIndex;
use App\Livewire\Community\Chat\Room as ChatRoom;
use App\Services\ChatAttachmentService;
use Illuminate\Support\Facades\Route;

// Sections with their own controller. Each keeps the route name from Sections::definitions();
// detail routes nest under the same name (e.g. commentary.show).
$sections = Sections::definitions();

// Public pages, once per language: English at the plain addresses, Arabic under /ar with
// route names prefixed "ar." (App\Constants\Locales). The `locale` action fixes each page's
// language; route() keeps links in the current one (App\Support\LocalizedUrlGenerator).
$publicRoutes = function () use ($sections): void {
    Route::get('/', HomeController::class)->name('home');

    // Site-wide search: the plain page, and JSON for the header dialog (Accept: application/json).
    Route::get(Search::PATH, SearchController::class)->name(Search::ROUTE);

    // Sections with their own controller (detail routes nest under the section's name, e.g. commentary.show).
    Route::get($sections[Sections::ABOUT]['path'], AboutController::class)->name($sections[Sections::ABOUT]['route']);
    Route::get($sections[Sections::CV]['path'], CvController::class)->name($sections[Sections::CV]['route']);
    Route::get($sections[Sections::PUBLICATIONS]['path'], PublicationController::class)->name($sections[Sections::PUBLICATIONS]['route']);
    // A full text read on the site only: the reader page (the bytes come from publications.stream, below).
    Route::get($sections[Sections::PUBLICATIONS]['path'].'/{publication}/'.DocumentViewer::READ_SEGMENT, [DocumentReaderController::class, 'publication'])
        ->where('publication', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->name(DocumentViewer::PUBLICATION_READ_ROUTE);
    Route::get($sections[Sections::AWARDS]['path'], AwardController::class)->name($sections[Sections::AWARDS]['route']);

    Route::get($sections[Sections::VIDEOS]['path'], [VideoController::class, 'index'])->name($sections[Sections::VIDEOS]['route']);
    Route::get($sections[Sections::VIDEOS]['path'].'/{slug}', [VideoController::class, 'show'])->name($sections[Sections::VIDEOS]['route'].'.show');

    Route::get($sections[Sections::PICTURES]['path'], [PictureController::class, 'index'])->name($sections[Sections::PICTURES]['route']);
    Route::get($sections[Sections::PICTURES]['path'].'/{album}', [PictureController::class, 'show'])->name($sections[Sections::PICTURES]['route'].'.show');

    Route::get($sections[Sections::TEACHING]['path'], [TeachingMaterialController::class, 'index'])->name($sections[Sections::TEACHING]['route']);
    Route::get($sections[Sections::TEACHING]['path'].'/{material}/'.DocumentViewer::READ_SEGMENT, [DocumentReaderController::class, 'teaching'])
        ->whereNumber('material')
        ->name(DocumentViewer::TEACHING_READ_ROUTE);

    Route::get($sections[Sections::COMMENTARY]['path'], [CommentaryController::class, 'index'])->name($sections[Sections::COMMENTARY]['route']);
    Route::get($sections[Sections::COMMENTARY]['path'].'/{slug}', [CommentaryController::class, 'show'])->name($sections[Sections::COMMENTARY]['route'].'.show');

    Route::get($sections[Sections::OTHER]['path'], [OtherItemController::class, 'index'])->name($sections[Sections::OTHER]['route']);
    Route::get($sections[Sections::OTHER]['path'].'/{slug}', [OtherItemController::class, 'show'])->name($sections[Sections::OTHER]['route'].'.show');

    Route::get($sections[Sections::TRIBUTES]['path'], [TributeController::class, 'index'])->name($sections[Sections::TRIBUTES]['route']);
    Route::get($sections[Sections::TRIBUTES]['path'].'/new', [TributeController::class, 'create'])->name($sections[Sections::TRIBUTES]['route'].'.create');
    Route::post($sections[Sections::TRIBUTES]['path'].'/new', [TributeController::class, 'edit'])->name($sections[Sections::TRIBUTES]['route'].'.edit');
    Route::post($sections[Sections::TRIBUTES]['path'].'/preview', [TributeController::class, 'preview'])->name($sections[Sections::TRIBUTES]['route'].'.preview');
    Route::get($sections[Sections::TRIBUTES]['path'].'/preview', [TributeController::class, 'previewAgain'])->name($sections[Sections::TRIBUTES]['route'].'.preview.show');
    Route::post($sections[Sections::TRIBUTES]['path'], [TributeController::class, 'store'])->name($sections[Sections::TRIBUTES]['route'].'.store');
    Route::get($sections[Sections::TRIBUTES]['path'].'/thank-you', [TributeController::class, 'thanks'])->name($sections[Sections::TRIBUTES]['route'].'.thanks');
    Route::get($sections[Sections::TRIBUTES]['path'].'/{tribute}/card', [TributeController::class, 'card'])
        ->whereNumber('tribute')
        ->name(TributeCards::ROUTE);

    // Scientific Community: public page with the application form, then the members-only
    // chat (Livewire). The chat routes check membership on every request, including
    // Livewire updates (EnsureCommunityMember is also a persistent Livewire middleware).
    Route::get($sections[Sections::COMMUNITY]['path'], [CommunityController::class, 'index'])->name($sections[Sections::COMMUNITY]['route']);
    Route::post($sections[Sections::COMMUNITY]['path'].'/apply', [CommunityController::class, 'store'])
        ->middleware('throttle:'.RateLimits::COMMUNITY_SIGNUP)
        ->name($sections[Sections::COMMUNITY]['route'].'.apply');

    // The old channel addresses (/community/chat/general and so on) move permanently to the one room.
    Route::get($sections[Sections::COMMUNITY]['path'].'/chat/{channel}', ChatController::class)
        ->where('channel', '[a-z0-9-]+')
        ->name($sections[Sections::COMMUNITY]['route'].'.chat.legacy');

    // The privacy page that explains analytics (served only while analytics is on).
    Route::get(Analytics::PRIVACY_PATH, PrivacyController::class)->name(Analytics::PRIVACY_ROUTE);
};

Route::group([Locales::ACTION_KEY => Locales::DEFAULT, 'middleware' => EnsureSectionVisible::class], $publicRoutes);

foreach (Locales::prefixed() as $locale) {
    Route::group(['prefix' => Locales::prefix($locale), 'as' => $locale.'.', Locales::ACTION_KEY => $locale, 'middleware' => EnsureSectionVisible::class], $publicRoutes);
}

// The language switcher: keeps the choice, then opens the same page in that language.
Route::get(Locales::SWITCH_PATH.'/{locale}', LocaleController::class)
    ->whereIn('locale', Locales::all())
    ->name(Locales::SWITCH_ROUTE);

// Crawlers: the sitemap of published content and the robots rules (no static files, so both follow APP_URL).
Route::get(Seo::SITEMAP_PATH, [SitemapController::class, 'index'])->name(Seo::SITEMAP_ROUTE);
Route::get(Seo::SITEMAP_LOCALE_PATH, [SitemapController::class, 'show'])->whereIn('locale', Locales::all())->name(Seo::SITEMAP_LOCALE_ROUTE);
Route::get(Seo::ROBOTS_PATH, RobotsController::class)->name(Seo::ROBOTS_ROUTE);

// Teaching files are the same in every language.
Route::get($sections[Sections::TEACHING]['path'].'/{material}/download', [TeachingMaterialController::class, 'download'])
    ->whereNumber('material')
    ->middleware(EnsureSectionVisible::class)
    ->name($sections[Sections::TEACHING]['route'].'.download');

// The documents read on the site only: the bytes behind the reader (signed, short-lived, bound to the
// session, refused when opened as a page) and the checked download of publications that allow one.
// Named under their section, so a hidden section hides them too.
Route::get($sections[Sections::PUBLICATIONS]['path'].'/{publication}/'.DocumentViewer::STREAM_SEGMENT, [DocumentStreamController::class, 'publication'])
    ->whereNumber('publication')
    ->middleware(['signed', 'throttle:'.RateLimits::DOCUMENT_VIEW, EnsureSectionVisible::class])
    ->name(DocumentViewer::PUBLICATION_STREAM_ROUTE);
Route::get($sections[Sections::TEACHING]['path'].'/{material}/'.DocumentViewer::STREAM_SEGMENT, [DocumentStreamController::class, 'teaching'])
    ->whereNumber('material')
    ->middleware(['signed', 'throttle:'.RateLimits::DOCUMENT_VIEW, EnsureSectionVisible::class])
    ->name(DocumentViewer::TEACHING_STREAM_ROUTE);
Route::get($sections[Sections::PUBLICATIONS]['path'].'/{publication}/'.DocumentViewer::DOWNLOAD_SEGMENT, [PublicationFileController::class, 'download'])
    ->whereNumber('publication')
    ->middleware(EnsureSectionVisible::class)
    ->name(DocumentViewer::PUBLICATION_DOWNLOAD_ROUTE);

// The pictures and video files of drafts and trashed records: short-lived signed addresses only
// (App\Support\MediaUrlGenerator), the same in every language.
Route::get(WithheldMedia::PATH.'/{media}/{path}', WithheldMediaController::class)
    ->whereNumber('media')
    ->where('path', '.+')
    ->middleware('signed:relative')
    ->name(WithheldMedia::ROUTE);

// One room: /community/chat. Attachments are staged in a temporary area first and
// served only through signed links that check membership again.
Route::middleware(['auth', 'verified', EnsureCommunityMember::ALIAS])
    ->prefix($sections[Sections::COMMUNITY]['path'].'/chat')
    ->name($sections[Sections::COMMUNITY]['route'].'.chat')
    ->group(function () {
        Route::get('/', ChatRoom::class);
        Route::post('/uploads', [ChatUploadController::class, 'store'])
            ->middleware('throttle:'.RateLimits::CHAT_UPLOAD)
            ->name('.uploads.store');
        Route::delete('/uploads/{upload}', [ChatUploadController::class, 'destroy'])
            ->whereUuid('upload')
            ->name('.uploads.destroy');
        Route::get('/attachments/{media}/{variant}', ChatAttachmentController::class)
            ->middleware('signed')
            ->whereNumber('media')
            ->whereIn('variant', [ChatAttachmentService::VARIANT_ORIGINAL, ChatAttachmentService::VARIANT_THUMB, ChatAttachmentService::VARIANT_MEDIUM])
            ->name('.attachments.show');
    });

// First-party analytics (off until approved): the beacon endpoint. The privacy page that
// explains it is a public page (above).
Route::post(Analytics::COLLECT_PATH, AnalyticsCollectController::class)
    ->middleware('throttle:'.RateLimits::ANALYTICS_COLLECT)
    ->name(Analytics::COLLECT_ROUTE);

// Design-system review page. Served only in the local environment (404 elsewhere).
Route::get('/styleguide', StyleguideController::class)
    ->middleware(EnsureLocalEnvironment::class)
    ->name('styleguide');

// The colour theme (System, Light, Dark): kept on the account when signed in, in a cookie otherwise.
Route::patch(ThemeSettings::PATH, [ThemeController::class, 'update'])->name(ThemeSettings::ROUTE);

// Admin › Appearance: a signed link shows a theme's draft on the live site to the admin who opened it.
Route::get(Appearance::PREVIEW_END_PATH, [AppearancePreviewController::class, 'end'])->name(Appearance::PREVIEW_END_ROUTE);
Route::get(Appearance::PREVIEW_PATH, [AppearancePreviewController::class, 'show'])
    ->middleware(['auth', 'verified', 'signed', 'permission:'.Permissions::MANAGE_APPEARANCE])
    ->whereNumber('theme')
    ->name(Appearance::PREVIEW_ROUTE);

// Signed-in users (any role) manage their own name, email, password and two-factor here.
Route::get('/account', [AccountController::class, 'show'])
    ->middleware(['auth', 'verified'])
    ->name(AdminNavigation::ACCOUNT_ROUTE);

// Admin dashboard: staff roles only (Spatie role middleware) with a verified email.
// Two-factor authentication is recommended, not required (a dashboard card suggests it).
// Permissions are checked per page (Spatie permission middleware) and per action (Policies).
Route::middleware(['auth', 'verified', 'role:'.implode('|', Roles::staff())])
    ->prefix('admin')
    ->name(AdminNavigation::ROUTE_PREFIX)
    ->group(function () {
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::post(AdminUx::TWO_FACTOR_REMINDER_PATH, TwoFactorReminderController::class)
            ->name(substr(AdminUx::TWO_FACTOR_REMINDER_ROUTE, strlen(AdminNavigation::ROUTE_PREFIX)));

        // The command palette's content search (JSON).
        Route::get(AdminUx::SEARCH_PATH, AdminSearchController::class)
            ->middleware(['permission:'.Permissions::MANAGE_CONTENT, 'throttle:60,1'])
            ->name(substr(AdminUx::SEARCH_ROUTE, strlen(AdminNavigation::ROUTE_PREFIX)));

        // Content screens (Livewire): one index with create and edit forms per type,
        // the single profile form and the media library. Each route takes the
        // permission of its navigation item; actions are authorised by policy.
        Route::middleware('permission:'.Permissions::MANAGE_CONTENT)->group(function () {
            Route::get(AdminNavigation::get(AdminNavigation::PROFILE)['path'], EditProfile::class)
                ->name(substr(ContentTypes::indexRoute(ContentTypes::PROFILE), strlen(AdminNavigation::ROUTE_PREFIX)));

            $screens = [
                ContentTypes::CV_ENTRY => [CvEntryIndex::class, CvEntryForm::class],
                ContentTypes::PUBLICATION => [PublicationIndex::class, PublicationForm::class],
                ContentTypes::AWARD => [AwardIndex::class, AwardForm::class],
                ContentTypes::COMMENTARY => [CommentaryIndex::class, CommentaryForm::class],
                ContentTypes::TEACHING_MATERIAL => [TeachingMaterialIndex::class, TeachingMaterialForm::class],
                ContentTypes::OTHER_ITEM => [OtherItemIndex::class, OtherItemForm::class],
                ContentTypes::VIDEO => [VideoIndex::class, VideoForm::class],
                ContentTypes::ALBUM => [AlbumIndex::class, AlbumForm::class],
            ];

            foreach ($screens as $type => [$index, $form]) {
                $path = AdminNavigation::get(ContentTypes::get($type)['nav'])['path'];
                $name = substr(ContentTypes::indexRoute($type), strlen(AdminNavigation::ROUTE_PREFIX));
                $parameter = ContentTypes::routeParameter($type);

                Route::get($path, $index)->name($name);
                Route::get($path.'/create', $form)->name($name.'.create');
                Route::get($path.'/{'.$parameter.':id}/edit', $form)->whereNumber($parameter)->name($name.'.edit');
            }

            // Arabic names of the categories, courses, topics and tags editors type in English.
            Route::get(AdminNavigation::get(AdminNavigation::TERMS)['path'], TermIndex::class)
                ->name(substr(AdminNavigation::routeFor(AdminNavigation::TERMS), strlen(AdminNavigation::ROUTE_PREFIX)));

            // Page copy: the list of pages, one edit screen each, and the error pages drawn with their drafts.
            $pages = AdminNavigation::get(AdminNavigation::PAGES)['path'];
            $pagesName = substr(AdminNavigation::routeFor(AdminNavigation::PAGES), strlen(AdminNavigation::ROUTE_PREFIX));

            Route::get($pages, PageIndex::class)->name($pagesName);
            Route::get($pages.'/{'.Pages::ROUTE_PARAMETER.'}/edit', PageEdit::class)->whereIn(Pages::ROUTE_PARAMETER, Pages::all())->name($pagesName.'.edit');
            Route::get($pages.'/{'.Pages::ROUTE_PARAMETER.'}/preview/{code}', PageErrorPreviewController::class)
                ->whereIn(Pages::ROUTE_PARAMETER, [Pages::ERRORS])
                ->whereIn('code', array_map('strval', ErrorPages::codes()))
                ->name($pagesName.'.error-preview');

            Route::get(AdminNavigation::get(AdminNavigation::MEDIA_LIBRARY)['path'], MediaLibrary::class)
                ->name(substr(AdminNavigation::routeFor(AdminNavigation::MEDIA_LIBRARY), strlen(AdminNavigation::ROUTE_PREFIX)));
        });

        Route::get(AdminNavigation::get(AdminNavigation::TRIBUTES)['path'], TributeModeration::class)
            ->middleware('permission:'.Permissions::MODERATE_TRIBUTES)
            ->name(substr(AdminNavigation::routeFor(AdminNavigation::TRIBUTES), strlen(AdminNavigation::ROUTE_PREFIX)));

        // Community: the approval queue and member list share one screen; chat reports have their own.
        Route::middleware('permission:'.Permissions::MANAGE_COMMUNITY)->group(function () {
            Route::get(AdminNavigation::get(AdminNavigation::APPLICATIONS)['path'], CommunityApplications::class)
                ->name(substr(AdminNavigation::routeFor(AdminNavigation::APPLICATIONS), strlen(AdminNavigation::ROUTE_PREFIX)));
            Route::get(AdminNavigation::get(AdminNavigation::MEMBERS)['path'], CommunityApplications::class)
                ->name(substr(AdminNavigation::routeFor(AdminNavigation::MEMBERS), strlen(AdminNavigation::ROUTE_PREFIX)));
        });

        Route::get(AdminNavigation::get(AdminNavigation::CHAT_REPORTS)['path'], ChatReports::class)
            ->middleware('permission:'.Permissions::MODERATE_CHAT)
            ->name(substr(AdminNavigation::routeFor(AdminNavigation::CHAT_REPORTS), strlen(AdminNavigation::ROUTE_PREFIX)));

        // Audience: the analytics report and its CSV exports (admins and editors).
        Route::middleware('permission:'.Permissions::VIEW_ANALYTICS)->group(function () {
            $name = substr(Analytics::ADMIN_ROUTE, strlen(AdminNavigation::ROUTE_PREFIX));

            Route::get(Analytics::ADMIN_PATH, [AnalyticsController::class, 'index'])->name($name);
            Route::get(Analytics::ADMIN_PATH.'/export/{export}', [AnalyticsController::class, 'export'])
                ->whereIn('export', Analytics::exports())
                ->name(substr(Analytics::EXPORT_ROUTE, strlen(AdminNavigation::ROUTE_PREFIX)));
        });

        // Settings: staff and community accounts, and the site settings. Both admin only.
        Route::get(AdminNavigation::get(AdminNavigation::USERS)['path'], UserIndex::class)
            ->middleware('permission:'.Permissions::MANAGE_USERS)
            ->name(substr(AdminNavigation::routeFor(AdminNavigation::USERS), strlen(AdminNavigation::ROUTE_PREFIX)));
        Route::get(AdminNavigation::get(AdminNavigation::SITE_SETTINGS)['path'], SiteSettings::class)
            ->middleware('permission:'.Permissions::MANAGE_SETTINGS)
            ->name(substr(AdminNavigation::routeFor(AdminNavigation::SITE_SETTINGS), strlen(AdminNavigation::ROUTE_PREFIX)));
        Route::get(AdminNavigation::get(AdminNavigation::APPEARANCE)['path'], AppearanceSettings::class)
            ->middleware('permission:'.Permissions::MANAGE_APPEARANCE)
            ->name(substr(AdminNavigation::routeFor(AdminNavigation::APPEARANCE), strlen(AdminNavigation::ROUTE_PREFIX)));
    });
