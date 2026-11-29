<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Albums\Form as AlbumForm;
use App\Models\Album;
use App\Models\Commentary;
use App\Models\OtherItem;
use App\Models\Publication;
use App\Models\User;
use App\Models\Video;
use App\Services\AlbumService;
use App\Services\CommentaryService;
use App\Services\OtherItemService;
use App\Services\PublicationService;
use App\Services\VideoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A record in the trash keeps its address: the slug is unique in the database
 * across trashed records too, so a new record with the same title takes the
 * next free slug (instead of failing on save) and a typed slug that a trashed
 * record holds is refused with a message.
 */
class TrashedSlugsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_new_record_titled_like_a_trashed_one_takes_the_next_slug_in_every_slugged_type(): void
    {
        $types = [
            [Album::class, AlbumService::class],
            [Video::class, VideoService::class],
            [OtherItem::class, OtherItemService::class],
            [Publication::class, PublicationService::class],
            [Commentary::class, CommentaryService::class],
        ];

        foreach ($types as [$model, $service]) {
            $trashed = $model::factory()->create(['title' => 'Field days', 'slug' => 'field-days']);
            app($service)->delete($trashed);
            $this->assertSoftDeleted($trashed);

            $data = $model::factory()->make(['title' => 'Field days', 'slug' => null])->getAttributes();
            $created = app($service)->create(['title' => 'Field days'] + array_diff_key($data, ['slug' => null, 'title' => null]));

            $this->assertSame('field-days-2', $created->slug, $model);

            // Restored, the first record still answers at its own address.
            $this->assertSame('field-days', app($service)->restore((int) $trashed->getKey())->slug, $model);
        }
    }

    #[Test]
    public function a_typed_slug_held_by_a_trashed_record_is_refused_with_a_message(): void
    {
        $editor = User::factory()->editor()->create();
        $trashed = Album::factory()->create(['title' => 'Field days', 'slug' => 'field-days']);
        app(AlbumService::class)->delete($trashed);

        Livewire::actingAs($editor)->test(AlbumForm::class)
            ->set('form.title', 'Another album')
            ->set('form.slug', 'field-days')
            ->call('save')
            ->assertHasErrors(['form.slug']);

        $this->assertSame(0, Album::query()->count());
    }
}
