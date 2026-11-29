<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Album;
use App\Repositories\Contracts\AlbumRepositoryInterface;

/**
 * @extends BaseContentRepository<Album>
 */
class EloquentAlbumRepository extends BaseContentRepository implements AlbumRepositoryInterface
{
    protected array $searchColumns = ['title', 'description'];

    protected array $sortableColumns = ['title'];

    protected array $publishedWith = ['media'];

    public function __construct(Album $album)
    {
        parent::__construct($album);
    }

    public function findBySlug(string $slug): ?Album
    {
        return $this->query()->with($this->publishedWith)->where('slug', $slug)->first();
    }

    public function findPublishedBySlug(string $slug): ?Album
    {
        return $this->publishedQuery()->where('slug', $slug)->first();
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        // Records in the trash keep their address (the slug is unique in the database across them
        // too), so a restored record still answers at it and a new one takes the next free slug.
        return $this->query()
            ->withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    public function newestPublished(): ?Album
    {
        return $this->query()->published()->with($this->publishedWith)
            ->orderByDesc('published_at')->orderByDesc($this->model->getKeyName())
            ->first();
    }
}
