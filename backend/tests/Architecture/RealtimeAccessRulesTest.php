<?php

use Tests\Architecture\SourceScanner;

// Task P3-09, step 9.3: a file that takes people out of projects, workspaces or a tenant by changing rows in bulk, which
// sends no model events, tells the realtime channels itself. Roles and members changed one by one do it by their events.

it('moves the realtime channels wherever members are changed in bulk', function () {
    $violations = [];
    $found = 0;
    foreach (SourceScanner::files('app') as $path => $source) {
        $code = SourceScanner::code($source);
        foreach (explode(';', $code) as $statement) {
            if (preg_match('/\b(?:ProjectMember|WorkspaceMember|TenantUser)::query\(\)/', $statement) !== 1 || preg_match('/->(?:delete|forceDelete|update)\s*\(/', $statement) !== 1) {
                continue;
            }
            // One model at a time: its events say so.
            if (preg_match('/->first\(\)\?->delete\(\)|->each->delete\(\)/', $statement) === 1) {
                continue;
            }
            $found++;
            if (preg_match('/->narrowed\(\)/', $code) !== 1) {
                $violations[] = $path;
            }
        }
    }

    expect($violations)->toBe([])->and($found)->toBeGreaterThan(2);
});
