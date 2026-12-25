<?php

namespace App\Modules\Work\Domain;

/**
 * The kinds of file that can be attached, by extension. Anything else is refused: no SVG or HTML (they run in a browser),
 * no programs, no archives and no Office file with macros. Whether the content of a file is what its extension says is
 * the question of FileInspector.
 */
enum AttachmentType: string
{
    case Png = 'png';
    case Jpeg = 'jpg';
    case Gif = 'gif';
    case Webp = 'webp';
    case Pdf = 'pdf';
    case Text = 'txt';
    case Csv = 'csv';
    case Word = 'docx';
    case Excel = 'xlsx';
    case PowerPoint = 'pptx';

    /** The kind the extension of a file name asks for; null when it may not be attached. */
    public static function ofName(string $name): ?self
    {
        $dot = strrpos($name, '.');
        $extension = $dot === false ? '' : strtolower(substr($name, $dot + 1));

        return $extension === 'jpeg' ? self::Jpeg : self::tryFrom($extension);
    }

    /** The type kept with the file, whatever the client claimed. */
    public function mimeType(): string
    {
        return match ($this) {
            self::Png => 'image/png',
            self::Jpeg => 'image/jpeg',
            self::Gif => 'image/gif',
            self::Webp => 'image/webp',
            self::Pdf => 'application/pdf',
            self::Text => 'text/plain',
            self::Csv => 'text/csv',
            self::Word => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            self::Excel => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::PowerPoint => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        };
    }
}
