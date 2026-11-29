<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Profile;

use App\Constants\AdminUx;
use App\Constants\ContentStatus;
use App\Constants\ContentTypes;
use App\Constants\Locales;
use App\Constants\MediaCollections;
use App\Constants\MediaTreatment;
use App\Constants\RevisionKind;
use App\Exceptions\ImagesNotReadyException;
use App\Http\Requests\Admin\ContentRequest;
use App\Http\Requests\Admin\ProfileRequest;
use App\Livewire\Admin\Concerns\ManagesImages;
use App\Livewire\Admin\ContentForm;
use App\Livewire\Admin\Pages\Edit as PageEditor;
use App\Models\Profile;
use App\Services\AbstractContentService;
use App\Services\ProfileService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The single profile (About page): created on first save, edited afterwards.
 *
 * Embedded, it is part of Admin › Pages › About, so that page's editor holds
 * everything the About page shows: its sections sit beside the page's own words
 * and are saved and published by the page's save bar (EVENT_PAGE_SAVED,
 * EVENT_PAGE_AUTOSAVED, EVENT_PAGE_PUBLISHED and EVENT_PAGE_DISCARDED), with no
 * save bar or history of their own. Like the page's words, edits to a published
 * profile are kept as a draft beside it (ProfileService::saveDraft()) and reach
 * visitors only when the page is published.
 */
class EditProfile extends ContentForm
{
    use ManagesImages;

    #[Locked]
    public bool $embedded = false;

    /** Set while an autosave runs: it keeps the empty key fact rows just added on screen (a Save tidies them away). */
    private bool $quiet = false;

    public function mount(bool $embedded = false): void
    {
        $this->embedded = $embedded;
        $this->initialise(app(ProfileService::class)->current());
        $this->showDraft();
        $this->loadImages();
    }

    /**
     * The About page's editor was saved: save the profile with it (a draft stays
     * a draft). A profile not yet started is left alone.
     */
    #[On(AdminUx::EVENT_PAGE_SAVED)]
    public function saveWithPage(): void
    {
        if (! $this->embedded || ! $this->isStarted()) {
            return;
        }

        if ($this->publishedProfile() === null) {
            $this->save();
            $this->keepPageAutosaving();

            return;
        }

        // A published profile is not changed by "Save draft": the edits wait beside it.
        try {
            $validated = $this->validate()['form'] ?? [];
        } catch (ValidationException $exception) {
            $this->toast(__('Not saved: some fields need attention. They are listed at the top of the form.'), AdminUx::TOAST_ERROR);

            throw $exception;
        }

        $this->keepDraft($validated, $this->restoredRevision ? RevisionKind::Restore : RevisionKind::Save);
        $this->restoredRevision = false;
    }

    /**
     * The About page's editor autosaved: keep the profile's changes too, quietly
     * (as a draft beside a published profile, in place on one not yet published).
     * With invalid fields nothing is saved and the save bar says why.
     */
    #[On(AdminUx::EVENT_PAGE_AUTOSAVED)]
    public function autosaveWithPage(): void
    {
        if (! $this->embedded || ! $this->isStarted()) {
            return;
        }

        $validator = Validator::make(['form' => $this->form], $this->rules(), $this->messages(), $this->validationAttributes());

        if ($validator->fails()) {
            $this->dispatch(AdminUx::EVENT_SAVED, blocked: __('Not saved yet: :reason', ['reason' => rtrim((string) $validator->errors()->first(), '.')]));

            return;
        }

        $validated = $validator->validated()['form'] ?? [];

        if ($this->publishedProfile() !== null) {
            $this->keepDraft($validated, RevisionKind::Autosave);

            return;
        }

        $data = $this->dataFrom($validated);
        $data['status'] = ContentStatus::Draft->value;
        $this->quiet = true;

        try {
            $record = $this->store($data);
        } catch (ImagesNotReadyException) {
            return;
        } finally {
            $this->quiet = false;
        }

        $this->wasEditing = true;
        $this->recordRevision($record, RevisionKind::Autosave);
    }

    /**
     * The About page's editor was published: publish the profile with it.
     */
    #[On(AdminUx::EVENT_PAGE_PUBLISHED)]
    public function publishWithPage(): void
    {
        if ($this->embedded && $this->isStarted()) {
            $hadDraft = app(ProfileService::class)->hasDraft($this->profile());
            $this->publish();
            $this->keepPageAutosaving();
            $this->announceDraft($hadDraft);
        }
    }

    /**
     * The About page's draft was discarded: drop the profile's unpublished changes
     * too, so the form shows the published profile again.
     */
    #[On(AdminUx::EVENT_PAGE_DISCARDED)]
    public function discardWithPage(): void
    {
        $profile = $this->profile();

        if (! $this->embedded || $profile === null) {
            return;
        }

        $this->authorize('update', $profile);
        $hadDraft = app(ProfileService::class)->hasDraft($profile);
        $this->form = $this->fromRecord(app(ProfileService::class)->discardDraft($profile));
        $this->resetErrorBag();
        $this->announceDraft($hadDraft);
    }

    /**
     * Keep the form beside the published profile as its unpublished changes.
     *
     * @param  array<string, mixed>  $validated
     */
    private function keepDraft(array $validated, RevisionKind $kind): void
    {
        $service = app(ProfileService::class);
        $profile = $this->publishedProfile();

        if ($profile === null) {
            return;
        }

        $this->authorize('update', $profile);
        $hadDraft = $service->hasDraft($profile);
        $blank = $kind === RevisionKind::Autosave ? $this->blankKeyFactRows() : [];
        $profile = $service->saveDraft($profile, $this->dataFrom($validated), auth()->user());
        $this->form = $this->fromRecord($service->withDraft($profile));
        $this->restoreBlankKeyFactRows($blank);
        $this->recordRevision($profile, $kind);
        $this->announceDraft($hadDraft);

        // The preview shows what is saved: the page's own save reloaded it before these changes were kept.
        $this->dispatch(AdminUx::EVENT_SAVED, at: now()->toIso8601String(), autosave: true);
    }

    /**
     * Open on the profile's unpublished changes when it has any (as a page block opens on its draft).
     */
    private function showDraft(): void
    {
        $profile = $this->profile();

        if ($profile !== null && app(ProfileService::class)->hasDraft($profile)) {
            $this->form = $this->fromRecord(app(ProfileService::class)->withDraft($profile));
        }
    }

    /**
     * Tell the page's editor when the profile gains or loses unpublished changes, so it shows or
     * hides its "saved as a draft" notice.
     */
    private function announceDraft(bool $hadDraft): void
    {
        if ($this->embedded && $hadDraft !== app(ProfileService::class)->hasDraft($this->profile())) {
            $this->dispatch(AdminUx::EVENT_EMBEDDED_DRAFT)->to(PageEditor::class);
        }
    }

    /**
     * A save of the profile reports itself to the save bar as any content form does, switching
     * autosave off once it is published; the page's editor autosaves either way, so say so again.
     */
    private function keepPageAutosaving(): void
    {
        $this->dispatch(AdminUx::EVENT_SAVED, at: now()->toIso8601String(), autosave: true);
    }

    private function profile(): ?Profile
    {
        $record = $this->record();

        return $record instanceof Profile ? $record : null;
    }

    private function publishedProfile(): ?Profile
    {
        $profile = $this->profile();

        return $profile?->isPublished() ? $profile : null;
    }

    /**
     * Embedded, the page's save bar keeps its own drafts; the profile is saved by
     * the page's Save and Publish rather than autosaved on its own.
     */
    public function autosave(): void
    {
        if (! $this->embedded) {
            $this->quiet = true;
            parent::autosave();
            $this->quiet = false;
        }
    }

    /**
     * Embedded, the page's own toast reports the save: only problems are shown here.
     */
    protected function toast(string $message, string $tone = AdminUx::TOAST_SUCCESS, ?array $undo = null): void
    {
        if (! $this->embedded || $tone !== AdminUx::TOAST_SUCCESS) {
            parent::toast($message, $tone, $undo);
        }
    }

    /**
     * Whether there is a profile, or a name has been typed for a new one.
     */
    private function isStarted(): bool
    {
        return $this->recordId !== null || trim((string) ($this->form['name'] ?? '')) !== '';
    }

    protected function type(): string
    {
        return ContentTypes::PROFILE;
    }

    protected function service(): AbstractContentService
    {
        return app(ProfileService::class);
    }

    protected function request(): ContentRequest
    {
        return new ProfileRequest;
    }

    protected function defaults(): array
    {
        return [
            'name' => '',
            'title' => null,
            'affiliation' => null,
            'short_bio' => null,
            'full_bio' => null,
            'expertise' => [],
            'key_facts' => [],
            'students_supervised' => null,
            'contact_email_public' => null,
            'contact_phone' => null,
            'contact_address' => null,
            'contact_note' => null,
            'status' => ContentStatus::Draft->value,
        ];
    }

    protected function view(): string
    {
        return 'livewire.admin.profile.edit-profile';
    }

    protected function viewData(): array
    {
        return $this->imagesViewData();
    }

    /**
     * The one profile is created on its first save and updated afterwards.
     */
    protected function store(array $data): Model
    {
        $this->authorizeRecord($this->record());
        $blank = $this->quiet ? $this->blankKeyFactRows() : [];
        $profile = app(ProfileService::class)->save($data, auth()->user());
        $this->recordId = (int) $profile->getKey();
        $this->form = $this->fromRecord($profile);
        $this->restoreBlankKeyFactRows($blank);
        $this->loadImages();

        return $profile;
    }

    protected function redirectsAfterCreate(): bool
    {
        return false;
    }

    protected function createdMessage(): string
    {
        return __('Profile saved.');
    }

    /**
     * Add an empty key fact row, in English or in a translation.
     */
    public function addKeyFact(?string $locale = null): void
    {
        $facts = $this->keyFacts($locale);
        $facts[] = ['label' => '', 'value' => ''];
        $this->setKeyFacts($locale, $facts);
    }

    public function removeKeyFact(int $index, ?string $locale = null): void
    {
        $facts = $this->keyFacts($locale);
        unset($facts[$index]);
        $this->setKeyFacts($locale, array_values($facts));
    }

    protected function transform(array $validated): array
    {
        return $this->cleanLists(parent::transform($validated));
    }

    protected function transformTranslation(array $validated, string $locale): array
    {
        $data = $this->cleanLists(parent::transformTranslation($validated, $locale));

        // An empty Arabic list is no translation: visitors see the English one.
        foreach (['expertise', 'key_facts'] as $list) {
            if (($data[$list] ?? null) === []) {
                $data[$list] = null;
            }
        }

        return $data;
    }

    /**
     * Expertise as trimmed non-empty phrases; key facts without empty rows.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function cleanLists(array $data): array
    {
        $data['expertise'] = array_values(array_filter(array_map(
            fn ($item): string => trim((string) $item),
            is_array($data['expertise'] ?? null) ? $data['expertise'] : [],
        )));

        $data['key_facts'] = array_values(array_filter(array_map(
            fn ($fact): array => ['label' => trim((string) ($fact['label'] ?? '')), 'value' => trim((string) ($fact['value'] ?? ''))],
            is_array($data['key_facts'] ?? null) ? $data['key_facts'] : [],
        ), fn (array $fact): bool => $fact['label'] !== '' || $fact['value'] !== ''));

        return $data;
    }

    /**
     * The key fact rows still empty (just added, not filled in yet), by language and position:
     * a save leaves them out, but they stay on screen until they are filled in or removed.
     *
     * @return array<string, array{count: int, rows: list<int>}> '' is English
     */
    private function blankKeyFactRows(): array
    {
        $blank = [];

        foreach ([null, ...Locales::prefixed()] as $locale) {
            $facts = $this->keyFacts($locale);
            $rows = array_keys(array_filter($facts, fn (mixed $fact): bool => trim((string) ($fact['label'] ?? '')) === '' && trim((string) ($fact['value'] ?? '')) === ''));

            if ($rows !== []) {
                $blank[(string) $locale] = ['count' => count($facts), 'rows' => $rows];
            }
        }

        return $blank;
    }

    /**
     * @param  array<string, array{count: int, rows: list<int>}>  $blank  blankKeyFactRows() before the save
     */
    private function restoreBlankKeyFactRows(array $blank): void
    {
        foreach ($blank as $locale => ['count' => $count, 'rows' => $rows]) {
            $locale = $locale === '' ? null : $locale;
            $facts = $this->keyFacts($locale);

            if (count($facts) + count($rows) !== $count) {
                continue;
            }

            foreach ($rows as $index) {
                array_splice($facts, $index, 0, [['label' => '', 'value' => '']]);
            }

            $this->setKeyFacts($locale, $facts);
        }
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private function keyFacts(?string $locale): array
    {
        $facts = $this->isTranslation($locale)
            ? ($this->form[self::TRANSLATIONS][$locale]['key_facts'] ?? [])
            : ($this->form['key_facts'] ?? []);

        return is_array($facts) ? array_values($facts) : [];
    }

    /**
     * @param  list<array{label: string, value: string}>  $facts
     */
    private function setKeyFacts(?string $locale, array $facts): void
    {
        if ($this->isTranslation($locale)) {
            $this->form[self::TRANSLATIONS][$locale]['key_facts'] = $facts;
        } else {
            $this->form['key_facts'] = $facts;
        }
    }

    private function isTranslation(?string $locale): bool
    {
        return $locale !== null && in_array($locale, Locales::prefixed(), true);
    }

    protected function imageCollection(): string
    {
        return MediaCollections::PORTRAIT;
    }

    protected function defaultTreatment(): MediaTreatment
    {
        return MediaTreatment::Portrait;
    }

    protected function attachImage(Model $record, UploadedFile $file, array $details): Media
    {
        return app(ProfileService::class)->setPortrait($record, $file, $details);
    }
}
