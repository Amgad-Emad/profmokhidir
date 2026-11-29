<?php

namespace Tests\Feature\Documents;

use App\Constants\Disks;
use App\Constants\DocumentDelivery;
use App\Livewire\Admin\Publications\Form as PublicationForm;
use App\Livewire\Admin\TeachingMaterials\Form as TeachingMaterialForm;
use App\Models\Publication;
use App\Models\User;
use App\Rules\PdfSignature;
use App\Services\PublicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Admin › Publications and Teaching materials: "How visitors get this file"
 * (read on this site, the default for new records, or download). A file read
 * on the site must be a real PDF; the file is kept on the private disk.
 */
class DocumentAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        Storage::fake(Disks::PRIVATE);
        $this->editor = User::factory()->editor()->create();
    }

    private static function pdf(string $name = 'paper.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n".str_repeat('a', 4096));
    }

    #[Test]
    public function a_new_publication_is_read_on_the_site_and_its_pdf_kept_private(): void
    {
        Livewire::actingAs($this->editor)->test(PublicationForm::class)
            ->assertSet('form.delivery', DocumentDelivery::ViewOnly->value)
            ->assertSee('How visitors get this file')
            ->assertSee('data-document-delivery', false)
            ->set('form.title', 'Sorghum under drought')
            ->set('document', self::pdf())
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasNoErrors();

        $publication = Publication::query()->sole();
        $this->assertSame(DocumentDelivery::ViewOnly, $publication->delivery);
        $this->assertSame(Disks::PRIVATE, $publication->file()->disk);
        Storage::disk(Disks::PRIVATE)->assertExists($publication->file()->getPathRelativeToRoot());
        Storage::disk(Disks::PUBLIC)->assertMissing($publication->file()->getPathRelativeToRoot());
    }

    #[Test]
    public function a_file_read_on_the_site_must_be_a_real_pdf(): void
    {
        $publication = Publication::factory()->draft()->create(['delivery' => DocumentDelivery::ViewOnly]);

        $form = Livewire::actingAs($this->editor)->test(PublicationForm::class, ['publication' => $publication])
            ->set('document', UploadedFile::fake()->create('notes.docx', 12, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'))
            ->assertHasErrors(['document'])
            ->set('document', UploadedFile::fake()->createWithContent('fake.pdf', 'not a pdf at all'))
            ->assertHasErrors(['document']);

        $this->assertNull($publication->refresh()->file());

        // Offered as a download, Word files are accepted.
        $form->set('form.delivery', DocumentDelivery::Download->value)
            ->set('document', UploadedFile::fake()->create('notes.docx', 12, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'))
            ->assertHasNoErrors(['document']);

        $this->assertSame('notes.docx', $publication->refresh()->file()?->file_name);

        // The choice is stored with the upload (the file is attached at once): no moment where the
        // file is offered otherwise than the form says.
        $this->assertSame(DocumentDelivery::Download, $publication->delivery);
        $this->assertNotNull(app(PublicationService::class)->downloadUrl($publication));

        // Keeping a Word file but switching to "read on this site" is refused on save.
        $form->set('form.delivery', DocumentDelivery::ViewOnly->value)
            ->call('save')
            ->assertHasErrors(['form.delivery']);
        $this->assertSame(DocumentDelivery::Download, $publication->refresh()->delivery);
    }

    #[Test]
    public function a_pdf_uploaded_after_choosing_read_on_this_site_is_never_downloadable(): void
    {
        $publication = Publication::factory()->published()->downloadable()->create(['slug' => 'field-guide']);

        Livewire::actingAs($this->editor)->test(PublicationForm::class, ['publication' => $publication])
            ->set('form.delivery', DocumentDelivery::ViewOnly->value)
            ->set('document', self::pdf())
            ->assertHasNoErrors();

        // Not saved yet, yet already read on the site only.
        $publication->refresh();
        $this->assertSame(DocumentDelivery::ViewOnly, $publication->delivery);
        $this->assertNull(app(PublicationService::class)->downloadUrl($publication));
        $this->get(route(\App\Constants\DocumentViewer::PUBLICATION_DOWNLOAD_ROUTE, ['publication' => $publication->getKey()]))->assertForbidden();
    }

    #[Test]
    public function a_new_record_read_on_the_site_cannot_be_saved_with_a_word_file_waiting(): void
    {
        Livewire::actingAs($this->editor)->test(PublicationForm::class)
            ->set('form.title', 'Notes')
            ->set('form.delivery', DocumentDelivery::Download->value)
            ->set('document', UploadedFile::fake()->create('notes.docx', 12, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'))
            ->assertHasNoErrors(['document'])
            ->set('form.delivery', DocumentDelivery::ViewOnly->value)
            ->call('save')
            ->assertHasErrors(['form.delivery']);

        $this->assertSame(0, Publication::query()->count());
    }

    #[Test]
    public function an_older_file_still_on_the_public_disk_moves_to_the_private_disk_when_its_record_is_saved(): void
    {
        $publication = Publication::factory()->published()->downloadable()->create();
        app(\App\Services\MediaService::class)->attach($publication, \App\Support\PlaceholderDocument::pdf('Old'), \App\Constants\MediaCollections::FILE, [], Disks::PUBLIC);
        $this->assertSame(Disks::PUBLIC, $publication->refresh()->file()->disk);

        app(PublicationService::class)->update($publication, ['delivery' => DocumentDelivery::ViewOnly]);

        $this->assertSame(Disks::PRIVATE, $publication->refresh()->file()->disk);
        $copy = app(PublicationService::class)->duplicate($publication);
        $this->assertSame(Disks::PRIVATE, $copy->refresh()->file()->disk);
    }

    #[Test]
    public function the_teaching_form_asks_how_visitors_get_the_file_and_who_may_open_it(): void
    {
        Livewire::actingAs($this->editor)->test(TeachingMaterialForm::class)
            ->assertSet('form.delivery', DocumentDelivery::ViewOnly->value)
            ->assertSee('How visitors get this file')
            ->assertSee('Who may open this file')
            ->assertDontSee('Who may download');
    }

    #[Test]
    public function the_editors_open_link_shows_the_file_as_visitors_get_it(): void
    {
        $viewOnly = Publication::factory()->draft()->viewOnly()->withPdf()->create(['slug' => 'draft-paper']);
        $download = Publication::factory()->draft()->downloadable()->withPdf()->create(['slug' => 'field-guide']);

        Livewire::actingAs($this->editor)->test(PublicationForm::class, ['publication' => $viewOnly])
            ->assertSee(url('/publications/draft-paper/read'), false)
            ->assertDontSee('/storage/', false);
        Livewire::actingAs($this->editor)->test(PublicationForm::class, ['publication' => $download])
            ->assertSee(app(PublicationService::class)->downloadUrl($download), false);
    }

    #[Test]
    public function the_pdf_signature_rule_reads_the_file_not_its_name(): void
    {
        // Keep the uploads in variables: a fake upload's temporary file goes with the object.
        $real = self::pdf();
        $fake = UploadedFile::fake()->createWithContent('fake.pdf', 'MZ not a pdf');

        $this->assertTrue(PdfSignature::isPdf($real->getRealPath()));
        $this->assertFalse(PdfSignature::isPdf($fake->getRealPath()));
        $this->assertFalse(PdfSignature::isPdf(''));
    }
}
