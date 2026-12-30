<?php

namespace App\Modules\Notification\Application\Notifications;

use App\Modules\Notification\Domain\NotificationType;
use App\Modules\Notification\Infrastructure\Persistence\Models\NotificationPreference;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What the caller wants to be told of in the current tenant, and how. A type they never chose for is on in both channels. */
final class ManagePreferences
{
    public function __construct(private readonly MembershipVerifier $memberships, private readonly TenantContext $context) {}

    /** @return list<array{type: string, in_app: bool, by_email: bool}> every type there is */
    public function list(Request $request): array
    {
        $chosen = NotificationPreference::query()->where('tenant_user_id', $this->self($request))->get()
            ->keyBy(fn (NotificationPreference $choice): string => $choice->type->value);

        return array_map(fn (NotificationType $type): array => [
            'type' => $type->value,
            'in_app' => $chosen->get($type->value)->in_app ?? true,
            'by_email' => $chosen->get($type->value)->by_email ?? true,
        ], NotificationType::cases());
    }

    /** @param  array{in_app?: bool, by_email?: bool}  $changes  the channel left out stays as it is */
    public function change(Request $request, NotificationType $type, array $changes): void
    {
        $key = ['tenant_user_id' => $this->self($request), 'type' => $type->value];
        // One statement for each step, and each touches only what was sent: two changes at once both count.
        DB::transaction(function () use ($key, $changes): void {
            NotificationPreference::query()->insertOrIgnore([...$key, 'tenant_id' => $this->context->current(), 'in_app' => true, 'by_email' => true]);
            NotificationPreference::query()->where($key)->update($changes);
        });
    }

    private function self(Request $request): string
    {
        return (string) $this->memberships->activeMembershipId((string) $this->context->current(), (string) RequireHumanUser::personId($request));
    }
}
