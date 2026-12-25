<?php

namespace App\Modules\Work\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreAttachmentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['file' => ['bail', 'required', 'file', 'max:'.intdiv((int) config('attachments.max_bytes'), 1024)]];
    }

    public function upload(): UploadedFile
    {
        /** @var UploadedFile $file */
        $file = $this->file('file');

        return $file;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return ['file' => ['description' => 'The file, at most 10 MB: PNG, JPEG, GIF, WebP, PDF, TXT, CSV, DOCX, XLSX or PPTX, with content that matches the extension. No macros.', 'type' => 'file']];
    }
}
