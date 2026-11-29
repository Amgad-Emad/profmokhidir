<?php

namespace App\Models;

use App\Constants\Disks;
use App\Constants\MediaCollections;
use App\Models\Concerns\HasResponsiveImages;
use App\Models\Concerns\HasTranslatableContent;
use App\Models\Concerns\Publishable;
use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The single profile row. The portrait is the `portrait` media collection.
 */
#[Fillable([
    'name', 'title', 'affiliation', 'short_bio', 'full_bio', 'expertise', 'key_facts', 'students_supervised',
    'contact_email_public', 'contact_phone', 'contact_address', 'contact_note', 'status', 'published_at', 'sort_order', 'draft',
])]
class Profile extends Model implements HasMedia
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, HasResponsiveImages, HasTranslatableContent, InteractsWithMedia, Publishable;

    /**
     * Language-specific columns (English and Arabic); the first is the primary one.
     *
     * @var list<string>
     */
    public array $translatable = ['name', 'title', 'affiliation', 'short_bio', 'full_bio', 'expertise', 'key_facts', 'contact_note', 'contact_address'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expertise' => 'array',
            'key_facts' => 'array',
            'students_supervised' => 'integer',
            // Unpublished edits to a published profile (see ProfileService::saveDraft()).
            'draft' => 'array',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(MediaCollections::PORTRAIT)
            ->useDisk(Disks::PUBLIC)
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->registerResponsiveWebpConversions($media, [MediaCollections::PORTRAIT], responsive: true);
    }

    public function portrait(): ?Media
    {
        return $this->getFirstMedia(MediaCollections::PORTRAIT);
    }
}
