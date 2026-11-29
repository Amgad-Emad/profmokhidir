<?php

declare(strict_types=1);

namespace App\Services\Concerns;

use App\Constants\Disks;
use App\Constants\MediaCollections;
use App\Services\MediaService;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

/**
 * A publication's or teaching material's document always lives on the private
 * disk, where no /storage address reaches it. Files stored before the on-site
 * reader (on the public disk) are moved the first time their record is saved,
 * published, duplicated or restored, so the site never depends on the web
 * server hiding them, nor on documents:reconcile-disks having been run.
 */
trait KeepsDocumentsPrivate
{
    /**
     * @template TRecord of Model
     *
     * @param  TRecord  $record
     * @return TRecord
     */
    protected function keepDocumentPrivate(Model $record): Model
    {
        if (! $record instanceof HasMedia) {
            return $record;
        }

        $media = app(MediaService::class);
        $file = $media->first($record, MediaCollections::FILE);

        if ($file !== null && $file->disk !== Disks::PRIVATE) {
            $media->moveToDisk($file, $record, MediaCollections::FILE, Disks::PRIVATE);
            $this->flushCache();
        }

        return $record;
    }

    public function update(Model $model, array $data, ?\App\Models\User $actor = null): Model
    {
        return $this->keepDocumentPrivate(parent::update($model, $data, $actor));
    }

    public function publish(Model $model, ?\App\Models\User $actor = null): Model
    {
        return $this->keepDocumentPrivate(parent::publish($model, $actor));
    }

    public function duplicate(Model $model, ?\App\Models\User $actor = null): Model
    {
        // The original first: its copy is made from the private file.
        $this->keepDocumentPrivate($model);

        return $this->keepDocumentPrivate(parent::duplicate($model, $actor));
    }

    public function restore(int $id, ?\App\Models\User $actor = null): Model
    {
        return $this->keepDocumentPrivate(parent::restore($id, $actor));
    }
}
