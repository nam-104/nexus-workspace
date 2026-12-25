<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Modules\Work\Infrastructure\Services\AttachmentReader;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\TenantResolver;
use App\Shared\Infrastructure\Storage\TenantStorage;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * What the holder of a signed link is given. The link says who asked for it; everything else is asked again now, as that
 * person: the workspace and their account and membership are active, they see the task or the project, and the file is
 * still there. Someone who may not gets the 404 or 403 they would get signed in.
 */
final class DownloadAttachment
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantResolver $tenants,
        private readonly MembershipVerifier $memberships,
        private readonly AttachmentReader $reader,
        private readonly AttachmentAccess $access,
        private readonly TenantStorage $storage,
    ) {}

    /**
     * Ids from a link whose signature has been checked.
     *
     * @return array{name: string, mime_type: string, contents: string}
     */
    public function fetch(Request $request, string $tenantId, string $userId, string $attachmentId): array
    {
        $tenantId = $this->tenants->activeIdById($tenantId) ?? $this->gone();
        // The provider of the guard only finds active accounts.
        $user = Auth::guard('web')->getProvider()->retrieveById($userId) ?? $this->gone();
        Auth::setUser($user);

        return $this->context->run($tenantId, function () use ($request, $tenantId, $userId, $attachmentId): array {
            if (! $this->memberships->isActiveMember($tenantId, $userId)) {
                $this->gone();
            }

            $attachment = $this->reader->find($attachmentId) ?? $this->gone();
            $this->access->forView($request, $attachment);
            $contents = $this->storage->get($attachment->storage_path);

            if ($contents === null) {
                report(new RuntimeException("The file of attachment {$attachment->id} is missing from the disk."));
                $this->gone();
            }

            return ['name' => $attachment->original_name, 'mime_type' => $attachment->mime_type, 'contents' => $contents];
        });
    }

    private function gone(): never
    {
        throw (new ModelNotFoundException)->setModel(Attachment::class);
    }
}
