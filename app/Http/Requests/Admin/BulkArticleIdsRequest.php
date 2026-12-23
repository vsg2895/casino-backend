<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The ids a bulk article action applies to.
 *
 * Mirrors BulkNewsletterIdsRequest, with one addition: a CAP. News deletion
 * runs inline and opens a transaction per post — one to write the tombstone
 * and remove the row — so an unbounded list would hold a web request open for
 * as long as the editor's selection happened to be. Two hundred is well past
 * a full page of the listing and far short of a timeout; a bigger clear-out
 * belongs to the scheduled pruning, which is built for it.
 */
class BulkArticleIdsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids'   => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * The ids, de-duplicated.
     *
     * A list that names the same post twice must not make `requested` read 2
     * and `not_found` read 1 for one post that was deleted once.
     *
     * @return list<int>
     */
    public function ids(): array
    {
        return array_values(array_unique(array_map('intval', $this->validated('ids'))));
    }
}
