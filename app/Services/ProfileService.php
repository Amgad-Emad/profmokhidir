<?php

declare(strict_types=1);

namespace App\Services;

use App\Constants\CacheKeys;
use App\Constants\MediaCollections;
use App\Constants\MediaProperties;
use App\Constants\MediaTreatment;
use App\Models\Profile;
use App\Models\User;
use App\Repositories\Contracts\ProfileRepositoryInterface;
use App\Services\Concerns\GuardsImagePublishing;
use App\Support\RichText;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @extends AbstractContentService<Profile>
 */
class ProfileService extends AbstractContentService
{
    use GuardsImagePublishing;

    /** The column that keeps a published profile's unpublished changes. */
    public const string DRAFT = 'draft';

    public function __construct(
        ProfileRepositoryInterface $profiles,
        AuditLogService $audit,
        CacheRepository $cache,
        private readonly MediaService $media,
    ) {
        parent::__construct($profiles, $audit, $cache);
    }

    protected function cacheKey(): string
    {
        return CacheKeys::PROFILE;
    }

    /**
     * The sign-in screens show the portrait too, so they are cleared with the profile.
     *
     * @return list<string>
     */
    protected function cacheKeys(): array
    {
        return [CacheKeys::PROFILE, CacheKeys::AUTH_PORTRAIT];
    }

    /**
     * The published profile for the public site (cached).
     */
    public function get(): ?Profile
    {
        /** @var ProfileRepositoryInterface $repository */
        $repository = $this->repository;

        return $this->remember($this->cacheKey(), fn (): ?Profile => $repository->currentPublished());
    }

    /**
     * The profile row for the admin form, published or not.
     */
    public function current(): ?Profile
    {
        /** @var ProfileRepositoryInterface $repository */
        $repository = $this->repository;

        return $repository->current();
    }

    /**
     * Create on first save, update afterwards. Saving the profile itself
     * supersedes any unpublished changes kept beside it.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, ?User $actor = null): Profile
    {
        $existing = $this->current();
        $data[self::DRAFT] = null;

        return $existing === null ? $this->create($data, $actor) : $this->update($existing, $data, $actor);
    }

    /**
     * Keep edits to a published profile beside it, unpublished (Admin › Pages ›
     * About › Save draft, and its autosave): visitors keep the published
     * profile until the page is published. The data is what save() would
     * store, cleaned the same way; the status is never part of a draft.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDraft(Profile $profile, array $data, ?User $actor = null): Profile
    {
        unset($data['status'], $data['published_at'], $data['sort_order'], $data[self::DRAFT]);
        $data = $this->prepare($data, $profile);
        // Edits that leave the profile as it is published are no draft (so the page shows no draft notice).
        $unchanged = $this->comparable($this->withAttributes($profile, $data), array_keys($data)) == $this->comparable($profile, array_keys($data));

        /** @var Profile */
        return $this->repository->update($profile, [self::DRAFT => $unchanged ? null : $data]);
    }

    /**
     * Drop the unpublished changes of a profile.
     */
    public function discardDraft(Profile $profile): Profile
    {
        /** @var Profile */
        return $this->hasDraft($profile) ? $this->repository->update($profile, [self::DRAFT => null]) : $profile;
    }

    public function hasDraft(?Profile $profile): bool
    {
        return is_array($profile?->getAttribute(self::DRAFT)) && $profile->getAttribute(self::DRAFT) !== [];
    }

    /**
     * The profile as it would be once its unpublished changes are published
     * (an unsaved copy), for the edit screen and the signed preview.
     */
    public function withDraft(Profile $profile): Profile
    {
        return $this->hasDraft($profile) ? $this->withAttributes($profile, (array) $profile->getAttribute(self::DRAFT)) : $profile;
    }

    /**
     * What a signed preview of the About page shows: the published profile
     * with its unpublished changes, when it has any.
     */
    public function previewed(): ?Profile
    {
        $profile = $this->current();

        return $profile !== null && $profile->isPublished() && $this->hasDraft($profile) ? $this->withDraft($profile) : $this->get();
    }

    /**
     * The given columns in every language, without the empty ones, for telling a change from none.
     *
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function comparable(Profile $profile, array $columns): array
    {
        $values = [];

        foreach ($columns as $column) {
            $values[$column] = in_array($column, $profile->getTranslatableAttributes(), true)
                ? array_filter($profile->getTranslations($column), fn (mixed $value): bool => filled($value))
                : (blank($profile->getAttribute($column)) ? null : $profile->getAttribute($column));
        }

        return $values;
    }

    /**
     * An unsaved copy of the profile (same row, media included) holding other values.
     *
     * @param  array<string, mixed>  $data
     */
    private function withAttributes(Profile $profile, array $data): Profile
    {
        $copy = clone $profile;
        $copy->fill($data);

        return $copy;
    }

    protected function guardedImageCollections(): array
    {
        return [MediaCollections::PORTRAIT];
    }

    /**
     * @param  array<string, mixed>  $properties  keyed by MediaProperties
     */
    public function setPortrait(Profile $profile, string|UploadedFile $file, array $properties = []): Media
    {
        $properties[MediaProperties::TREATMENT] ??= MediaTreatment::Portrait->value;

        $media = $this->media->attach($profile, $file, MediaCollections::PORTRAIT, $properties);
        $this->flushCache();

        return $media;
    }

    public function removePortrait(Profile $profile, ?User $actor = null): void
    {
        $portrait = $this->media->first($profile, MediaCollections::PORTRAIT);

        if ($portrait !== null) {
            $this->media->remove($portrait, $actor);
        }

        $this->flushCache();
    }

    protected function prepare(array $data, $existing): array
    {
        if (array_key_exists('full_bio', $data)) {
            $data['full_bio'] = $this->eachLocale($data['full_bio'], fn (mixed $bio): ?string => RichText::sanitise(is_string($bio) ? $bio : null) ?: null);
        }

        foreach (['expertise', 'key_facts'] as $list) {
            if (array_key_exists($list, $data)) {
                $data[$list] = $this->eachLocale($data[$list], fn (mixed $items): mixed => is_array($items) ? array_values($items) : $items);
            }
        }

        if (array_key_exists('contact_email_public', $data) && is_string($data['contact_email_public'])) {
            $email = mb_strtolower(trim($data['contact_email_public']));
            $data['contact_email_public'] = $email === '' ? null : $email;
        }

        return $data;
    }
}
