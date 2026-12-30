<?php

namespace App\Modules\Notification\Domain;

/**
 * The names of the realtime channels, in one place for who signs and who publishes. "private-" is what makes the server ask
 * for a signature. Every name carries the tenant and its channel key (see ChannelKeys).
 */
final readonly class ChannelName
{
    public function __construct(private string $tenantId, private string $key) {}

    /** What everybody in the tenant may know, who just lost their place included: that the channels moved. */
    public function tenant(): string
    {
        return $this->name('tenant');
    }

    /** What concerns one person, wherever they are. */
    public function user(string $userId): string
    {
        return $this->name("user.{$userId}");
    }

    /** What everybody who sees the project may know: nothing about its tasks. */
    public function project(string $projectId): string
    {
        return $this->name("project.{$projectId}");
    }

    /** What is done to the tasks of the project, for who sees all of them. */
    public function projectTasks(string $projectId): string
    {
        return $this->name("project.{$projectId}.tasks");
    }

    private function name(string $of): string
    {
        return "private-tenant.{$this->tenantId}.{$this->key}.{$of}";
    }
}
