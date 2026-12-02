<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class ImportWarmupEmailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Route is already behind auth:sanctum.
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Validate by client extension: xlsx MIME detection is unreliable
            // (it is a zip under the hood), so a mimes rule would reject valid files.
            'file' => [
                'required',
                'file',
                // 20 MB — a 5 MB cap rejected lists of a few hundred thousand
                // addresses, which the batched importer handles fine. PHP's
                // upload_max_filesize / post_max_size and the web server's
                // client_max_body_size must allow at least as much.
                'max:20480',
                function (string $attribute, mixed $value, callable $fail): void {
                    $ext = $value instanceof UploadedFile
                        ? strtolower($value->getClientOriginalExtension())
                        : '';
                    if (! in_array($ext, ['xlsx', 'csv'], true)) {
                        $fail('The file must be an .xlsx or .csv spreadsheet.');
                    }
                },
            ],

            /*
             * TAGS APPLIED TO EVERY ADDRESS IN THE FILE.
             *
             * A file IS a batch in practice — one seeding run, one supplier,
             * one week's additions — which is exactly what makes a tag on it
             * meaningful when a schedule later picks who to warm.
             *
             * This import is synchronous, so unlike the Custom Receivers one
             * the choice is used in the same request and never stored.
             *
             * Optional, and an empty selection tags nothing — every import
             * that happened before this field existed stays exactly as it
             * was.
             */
            'tag_ids'   => ['sometimes', 'nullable', 'array', 'max:20'],
            'tag_ids.*' => ['integer', 'exists:receiver_tags,id'],
        ];
    }

    /**
     * The tag ids this upload applies, as integers.
     *
     * @return list<int>
     */
    public function tagIds(): array
    {
        $ids = $this->input('tag_ids');

        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }
}
