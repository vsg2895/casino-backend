<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Mail\ReceiverSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Spreadsheet upload.
 *
 * The file is the whole payload. Its size cap matters more than it looks: the
 * upload is staged to disk and only its id is queued, but a 20 MB ceiling is
 * what keeps one request from filling the disk before the job ever runs.
 */
class ImportMailgunReceiversRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:20480'],
            /*
             * Whose list this file is — ours or somebody else's. Optional only
             * because the column has a database default: an import that says
             * nothing is treated as `our_clients`, the same as every address
             * that predates the field.
             */
            'source_label' => ['sometimes', 'required', Rule::enum(ReceiverSource::class)],

            /*
             * TAGS APPLIED TO EVERY ADDRESS IN THE FILE.
             *
             * Chosen at upload beside the source, and for the same reason:
             * the upload and the processing are two requests, so the choice
             * has to be recorded now. A file IS a batch in practice, which is
             * exactly what makes a tag on it meaningful at send time.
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

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'file.mimes'              => 'Upload an .xlsx or .csv file.',
            'source_label.Illuminate\\Validation\\Rules\\Enum' => 'Choose either our clients or external clients.',
        ];
    }
}
