<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The media files the website cannot do without while a page is on it: the file of a published document
 * of the library. They stay out of the Trash, whoever asks (Media\Actions\TrashMedia); such a file is
 * replaced, or its document taken off the website first.
 *
 * In Shared\Contracts because the content lives in Cms, which uses Media: Media asking Cms directly
 * would close a cycle. Only the current website's files are ever named.
 */
interface PublishedFiles
{
    /**
     * Which of $mediaIds are such files now: one statement whatever their number, so under READ COMMITTED
     * it sees a publish committed while the caller waited for its row locks. It locks nothing.
     *
     * @param  list<int>  $mediaIds
     * @return list<int>
     */
    public function among(array $mediaIds): array;

    /**
     * Leaves these files out of a query of media rows, in that same query.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $media
     * @return Builder<TModel>
     */
    public function exclude(Builder $media): Builder;

    /**
     * Keeps these files alone in a query of media rows, in that same query.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $media
     * @return Builder<TModel>
     */
    public function only(Builder $media): Builder;
}
