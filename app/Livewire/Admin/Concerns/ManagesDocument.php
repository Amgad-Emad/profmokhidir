<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Concerns;

use App\Constants\DocumentDelivery;
use App\Constants\Uploads;
use App\Http\Requests\Admin\DocumentUploadRequest;
use App\Rules\PdfSignature;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The single document (PDF, DOCX, PPTX, ZIP; 50 MB) of a publication or
 * teaching material. On an existing record the file is attached as soon as
 * it is chosen; on a new record it is attached right after the first save.
 * A document read on the site only (form.delivery = view-only) must be a PDF:
 * the upload is checked for it, and so is the save when a file is already there.
 */
trait ManagesDocument
{
    use WithFileUploads;

    /** @var UploadedFile|null */
    public $document = null;

    abstract protected function attachDocument(Model $record, UploadedFile $file): Media;

    abstract protected function detachDocument(Model $record): void;

    abstract protected function currentDocument(Model $record): ?Media;

    public function updatedDocument(): void
    {
        $request = new DocumentUploadRequest;
        $messages = $request->messages();

        if ($this->readsOnSite()) {
            $messages[DocumentUploadRequest::FIELD.'.mimes'] = __('Only a PDF file can be read on the site. Export the document as PDF, or choose Download.');
        }

        $this->validate([DocumentUploadRequest::FIELD => $this->readsOnSite() ? Uploads::viewOnlyDocumentRules() : Uploads::documentRules()], $messages, $request->attributes());

        $record = $this->record();

        if ($record === null || $this->document === null) {
            return;
        }

        // The file is attached at once, so how it is offered must be stored first: a PDF chosen
        // just after ticking "Read on this site" is never downloadable, not even until Save.
        $this->storeDeliveryChoice($record);
        $this->attachDocument($record, $this->document);
        $this->document = null;
        $this->notify('File attached.');
    }

    public function removeDocument(): void
    {
        $record = $this->record();

        if ($record === null) {
            return;
        }

        $this->authorize('manageMedia', $record);
        $this->detachDocument($record);
        $this->notify('File removed.');
    }

    protected function attachPendingDocument(Model $record): void
    {
        if ($this->document instanceof UploadedFile) {
            $this->attachDocument($record, $this->document);
            $this->document = null;
        }
    }

    /**
     * Whether the form says the file is read on the site only.
     */
    protected function readsOnSite(): bool
    {
        return ($this->form['delivery'] ?? null) === DocumentDelivery::ViewOnly->value;
    }

    /**
     * Store the form's "how visitors get this file" on the record when it differs from what is stored.
     */
    private function storeDeliveryChoice(Model $record): void
    {
        $chosen = DocumentDelivery::tryFrom((string) ($this->form['delivery'] ?? ''));
        $stored = $record->getAttribute('delivery');

        if ($chosen !== null && $chosen !== $stored) {
            $this->authorize('update', $record);
            $this->service()->update($record, ['delivery' => $chosen], auth()->user());
        }
    }

    /**
     * Before a save: a record read on the site only must hold a real PDF, whether its file is
     * already attached or still waiting to be (a new record's file is attached after its first save).
     */
    protected function guardDocumentDelivery(): void
    {
        if (! $this->readsOnSite()) {
            return;
        }

        $record = $this->record();
        $file = $record === null ? null : $this->currentDocument($record);
        $attachedIsPdf = $file === null || in_array(strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION)), Uploads::VIEW_ONLY_EXTENSIONS, true);
        $pendingIsPdf = ! $this->document instanceof UploadedFile
            || (in_array(strtolower($this->document->getClientOriginalExtension()), Uploads::VIEW_ONLY_EXTENSIONS, true) && PdfSignature::isPdf((string) $this->document->getRealPath()));

        if (! $attachedIsPdf || ! $pendingIsPdf) {
            throw ValidationException::withMessages([
                self::FIELD_PREFIX.'delivery' => __('This file is not a PDF, so it cannot be read on the site. Upload a PDF, or choose Download.'),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function documentViewData(): array
    {
        $record = $this->record();

        return [
            'file' => $record === null ? null : $this->currentDocument($record),
            'fileHint' => $this->readsOnSite()
                ? __('A PDF up to :size (only a PDF can be read on the site).', ['size' => Uploads::documentMaxLabel()])
                : __('PDF, Word, PowerPoint or ZIP up to :size', ['size' => Uploads::documentMaxLabel()]),
            'fileAccept' => $this->readsOnSite() ? '.pdf' : '.'.implode(',.', Uploads::DOCUMENT_EXTENSIONS),
            'deliveryOptions' => collect(DocumentDelivery::cases())->mapWithKeys(fn (DocumentDelivery $delivery): array => [$delivery->value => [$delivery->label(), $delivery->hint()]])->all(),
        ];
    }
}
