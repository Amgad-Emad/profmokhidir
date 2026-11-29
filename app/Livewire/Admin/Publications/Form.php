<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Publications;

use App\Constants\ContentStatus;
use App\Constants\ContentTypes;
use App\Constants\DocumentDelivery;
use App\Constants\MediaCollections;
use App\Constants\PublicationType;
use App\Http\Requests\Admin\ContentRequest;
use App\Http\Requests\Admin\PublicationRequest;
use App\Livewire\Admin\Concerns\ManagesDocument;
use App\Livewire\Admin\ContentForm;
use App\Models\Publication;
use App\Services\AbstractContentService;
use App\Services\MediaService;
use App\Services\PublicationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Form extends ContentForm
{
    use ManagesDocument;

    public function mount(?Publication $publication = null): void
    {
        $this->initialise($publication);
    }

    protected function type(): string
    {
        return ContentTypes::PUBLICATION;
    }

    protected function service(): AbstractContentService
    {
        return app(PublicationService::class);
    }

    protected function request(): ContentRequest
    {
        return new PublicationRequest($this->recordId);
    }

    protected function defaults(): array
    {
        return [
            'title' => '',
            'slug' => null,
            'type' => PublicationType::JournalArticle->value,
            'authors' => null,
            'year' => null,
            'venue_publisher' => null,
            'doi' => null,
            'abstract' => null,
            'url' => null,
            'topic' => null,
            'is_featured' => false,
            // New files are read on the site only unless the editor chooses Download.
            'delivery' => DocumentDelivery::DEFAULT_FOR_NEW->value,
            'status' => ContentStatus::Draft->value,
        ];
    }

    protected function view(): string
    {
        return 'livewire.admin.publications.form';
    }

    protected function viewData(): array
    {
        $data = $this->documentViewData();
        // "Open" shows the file as visitors get it: its reader page, or the checked download (staff may open drafts).
        $record = $this->record();
        $data['fileUrl'] = $record === null || $data['file'] === null ? null : (app(PublicationService::class)->readUrl($record) ?? app(PublicationService::class)->downloadUrl($record));
        $data['types'] = PublicationType::labels();
        $data['topics'] = app(PublicationService::class)->distinct('topic');

        return $data;
    }

    protected function beforeStore(): void
    {
        $this->guardDocumentDelivery();
    }

    protected function afterCreate(Model $record): void
    {
        $this->attachPendingDocument($record);
    }

    protected function attachDocument(Model $record, UploadedFile $file): Media
    {
        $this->authorize('manageMedia', $record);

        return app(PublicationService::class)->attachFile($record, $file);
    }

    protected function detachDocument(Model $record): void
    {
        app(PublicationService::class)->removeFile($record, auth()->user());
    }

    protected function currentDocument(Model $record): ?Media
    {
        return app(MediaService::class)->first($record, MediaCollections::FILE);
    }
}
