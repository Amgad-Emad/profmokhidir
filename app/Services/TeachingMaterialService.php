<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Concerns\KeepsDocumentsPrivate;
use App\Constants\DocumentDelivery;
use App\Constants\DocumentViewer;
use App\Constants\CacheKeys;
use App\Constants\MediaCollections;
use App\Constants\Uploads;
use App\Constants\TeachingAccess;
use App\Constants\TeachingMaterialType;
use App\Models\TeachingMaterial;
use App\Models\User;
use App\Repositories\Contracts\TeachingMaterialRepositoryInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @extends AbstractContentService<TeachingMaterial>
 */
class TeachingMaterialService extends AbstractContentService
{
    use KeepsDocumentsPrivate;

    public function __construct(
        TeachingMaterialRepositoryInterface $materials,
        AuditLogService $audit,
        CacheRepository $cache,
        private readonly MediaService $media,
    ) {
        parent::__construct($materials, $audit, $cache);
    }

    protected function cacheKey(): string
    {
        return CacheKeys::TEACHING_MATERIALS;
    }

    protected function cacheKeys(): array
    {
        return [CacheKeys::TEACHING_MATERIALS, CacheKeys::TEACHING_MATERIALS.'.public', CacheKeys::TEACHING_MATERIALS.'.members'];
    }

    /**
     * Published materials whose file the visitor may download: members-only ones
     * only for approved members and staff. The public listing uses published()
     * instead, so members-only items appear with a note rather than a file.
     *
     * @return Collection<int, TeachingMaterial>
     */
    public function publishedFor(?User $viewer): Collection
    {
        /** @var TeachingMaterialRepositoryInterface $repository */
        $repository = $this->repository;

        if ($this->canSeeMembersMaterials($viewer)) {
            return $this->remember(CacheKeys::TEACHING_MATERIALS.'.members', fn (): Collection => $repository->publishedWithAccess(TeachingAccess::Public, TeachingAccess::Members));
        }

        return $this->remember(CacheKeys::TEACHING_MATERIALS.'.public', fn (): Collection => $repository->publishedWithAccess(TeachingAccess::Public));
    }

    public function canSeeMembersMaterials(?User $viewer): bool
    {
        return $viewer !== null && ($viewer->canAccessChat() || $viewer->canAccessAdmin());
    }

    /**
     * Whether the viewer may open the material's file at all (on the site, or as a download):
     * a published material's (members-only ones for members and staff); a draft's for staff.
     */
    public function canRead(TeachingMaterial $material, ?User $viewer): bool
    {
        if (! $material->isPublished() || (method_exists($material, 'trashed') && $material->trashed())) {
            return $viewer?->canAccessAdmin() ?? false;
        }

        return ! $material->isMembersOnly() || $this->canSeeMembersMaterials($viewer);
    }

    /**
     * Whether the viewer may download the file: only when it is not read on the site only.
     */
    public function canDownload(TeachingMaterial $material, ?User $viewer): bool
    {
        return ($material->delivery ?? DocumentDelivery::Download)->allowsDownload() && $this->canRead($material, $viewer);
    }

    /**
     * Group a list by course (untitled courses under an empty key last).
     *
     * @param  Collection<int, TeachingMaterial>  $materials
     * @return array<string, Collection<int, TeachingMaterial>>
     */
    public function groupByCourse(Collection $materials): array
    {
        $grouped = $materials->groupBy(fn (TeachingMaterial $material): string => (string) $material->course)->sortKeys();

        if ($grouped->has('')) {
            $untitled = $grouped->pull('');
            $grouped->put('', $untitled);
        }

        return $grouped->map(fn ($items) => $items->values())->all();
    }

    /**
     * Attach the file on the disk matching the material's access level.
     */
    public function attachFile(TeachingMaterial $material, string|UploadedFile $file): Media
    {
        $media = $this->media->attach($material, $file, MediaCollections::FILE, [], $material->fileDisk());
        $this->flushCache();

        return $media;
    }

    /**
     * URL of the material's file. Members-only files live on the private disk
     * and are reachable only through a temporary signed URL, which the download
     * route verifies before the permission check.
     */
    public function downloadUrl(TeachingMaterial $material): ?string
    {
        if ($material->isViewOnly() || $this->media->first($material, MediaCollections::FILE) === null) {
            return null;
        }

        if ($material->isMembersOnly()) {
            return URL::temporarySignedRoute('teaching.download', now()->addMinutes(TeachingAccess::SIGNED_URL_MINUTES), ['material' => $material->getKey()]);
        }

        return route('teaching.download', ['material' => $material->getKey()]);
    }

    /**
     * The on-site reader page of a material read on the site only (in the page's language).
     */
    public function readUrl(TeachingMaterial $material): ?string
    {
        $file = $this->media->first($material, MediaCollections::FILE);

        // Only a PDF can be read on the site. A record read on the site whose file is something else
        // (a Word file attached before the choice was saved) offers it neither way until it is fixed.
        if (! $material->isViewOnly() || $file === null || ! in_array(strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION)), Uploads::VIEW_ONLY_EXTENSIONS, true)) {
            return null;
        }

        return route(DocumentViewer::TEACHING_READ_ROUTE, ['material' => $material->getKey()]);
    }

    public function removeFile(TeachingMaterial $material, ?User $actor = null): void
    {
        $file = $this->media->first($material, MediaCollections::FILE);

        if ($file !== null) {
            $this->media->remove($file, $actor);
        }

        $this->flushCache();
    }

    protected function prepare(array $data, $existing): array
    {
        if (isset($data['type']) && is_string($data['type'])) {
            $data['type'] = TeachingMaterialType::from($data['type']);
        }

        if (isset($data['access']) && is_string($data['access'])) {
            $data['access'] = TeachingAccess::from($data['access']);
        }

        return $data;
    }
}
