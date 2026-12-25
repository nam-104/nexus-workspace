<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\URL;

/**
 * The address a file is downloaded from without signing in: signed by the framework, short-lived, and bound to the file,
 * the workspace and the person who asked. It proves only that they were given it: what they may see is asked again when
 * it is used (DownloadAttachment). The signature covers the path and the query, not the host, so a proxy does not break it.
 */
final class AttachmentLinks
{
    /** @return array{url: string, expires_at: CarbonInterface} */
    public function make(Attachment $attachment, string $userId): array
    {
        $expires = now()->addMinutes((int) config('attachments.link_minutes'));
        $path = URL::temporarySignedRoute('attachments.download', $expires, [
            'attachment' => $attachment->id, 'tenant' => $attachment->tenant_id, 'user' => $userId,
        ], absolute: false);

        return ['url' => url($path), 'expires_at' => $expires];
    }
}
