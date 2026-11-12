<?php

namespace App\Modules\Identity\Infrastructure\Services;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\UserDirectory;
use Illuminate\Support\Str;

class EloquentUserDirectory implements UserDirectory
{
    public function findByEmail(string $email): ?array
    {
        $user = User::query()->where('email', Str::lower(trim($email)))->first();

        return $user === null ? null : ['id' => (string) $user->id, 'email' => $user->email, 'status' => $user->status];
    }
}
