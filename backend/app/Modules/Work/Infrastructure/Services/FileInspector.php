<?php

namespace App\Modules\Work\Infrastructure\Services;

use App\Modules\Work\Domain\AttachmentType;
use DOMDocument;
use LogicException;
use SplFileObject;
use Symfony\Component\Mime\MimeTypes;
use ZipArchive;

/**
 * Whether a file holds what its extension says, judged from its bytes and never from what the client claims. An Office
 * file is a ZIP whose list of parts is read: it must declare the main part of its kind and nothing that holds macros.
 * Nothing is unpacked but that list. This is not a virus scan.
 */
final class FileInspector
{
    /** Text that a browser or a server would run. */
    private const NOT_PLAIN_TEXT = ['text/html', 'text/xml', 'text/x-php'];

    private const MAX_ENTRIES = 10000;

    private const MAX_PART_LIST_BYTES = 1024 * 1024;

    public function holds(AttachmentType $type, string $path): bool
    {
        $found = (string) MimeTypes::getDefault()->guessMimeType($path);

        return match ($type) {
            AttachmentType::Text, AttachmentType::Csv => $found === 'application/csv'
                || (str_starts_with($found, 'text/') && ! in_array($found, self::NOT_PLAIN_TEXT, true)),
            AttachmentType::Word, AttachmentType::Excel, AttachmentType::PowerPoint => in_array($found, ['application/zip', 'application/octet-stream', $type->mimeType()], true)
                && $this->isOffice($type, $path),
            default => $found === $type->mimeType(),
        };
    }

    private function isOffice(AttachmentType $type, string $path): bool
    {
        // Some builds of libzip also read a ZIP with something in front of it, a program for instance: not to be relied on.
        if ((new SplFileObject($path, 'rb'))->fread(4) !== "PK\x03\x04") {
            return false;
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            [$main, $declared] = $this->mainPart($type);

            if ($zip->numFiles > self::MAX_ENTRIES || $zip->locateName($main) === false) {
                return false;
            }

            for ($index = 0; $index < $zip->numFiles; $index++) {
                if (str_contains(strtolower((string) $zip->getNameIndex($index)), 'vbaproject')) {
                    return false;
                }
            }

            $list = $zip->statName('[Content_Types].xml');

            return $list !== false && $list['size'] <= self::MAX_PART_LIST_BYTES
                && $this->declares((string) $zip->getFromName('[Content_Types].xml'), '/'.$main, $declared);
        } finally {
            $zip->close();
        }
    }

    /** @return array{0: string, 1: string} the main part of an Office file of the kind, and the type it is declared with */
    private function mainPart(AttachmentType $type): array
    {
        $types = 'application/vnd.openxmlformats-officedocument.';

        return match ($type) {
            AttachmentType::Word => ['word/document.xml', $types.'wordprocessingml.document.main+xml'],
            AttachmentType::Excel => ['xl/workbook.xml', $types.'spreadsheetml.sheet.main+xml'],
            AttachmentType::PowerPoint => ['ppt/presentation.xml', $types.'presentationml.presentation.main+xml'],
            default => throw new LogicException("{$type->value} is no Office file."),
        };
    }

    /** Read as XML, so that a type written with character references is seen for what it is. */
    private function declares(string $xml, string $part, string $type): bool
    {
        if ($xml === '') {
            return false;
        }

        $document = new DOMDocument;
        $before = libxml_use_internal_errors(true);
        $read = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        if (! $read || $document->doctype !== null) {
            return false;
        }

        $found = false;

        foreach ($document->getElementsByTagName('*') as $element) {
            $declared = strtolower($element->getAttribute('ContentType'));

            if (str_contains($declared, 'macroenabled') || str_contains($declared, 'vbaproject')) {
                return false;
            }

            $found = $found || (strcasecmp($element->getAttribute('PartName'), $part) === 0 && $declared === $type);
        }

        return $found;
    }
}
