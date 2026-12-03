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

        return $user === null ? null : $this->describe($user);
    }

    public function register(string $email, string $fullName): array
    {
        $user = new User(['email' => Str::lower(trim($email)), 'full_name' => $fullName]);
        // 64 random hex characters, never shown to anyone: the owner chooses a real password from the invitation link.
        $user->password_hash = bin2hex(random_bytes(32));
        // password_set_at stays NULL: this is how an invitation tells an account nobody has a password for.
        $user->password_set_at = null;
        $user->status = 'ACTIVE';
        $user->save();

        return $this->describe($user);
    }

    /**
     * @return array{id: string, email: string, status: string}
     */
    private function describe(User $user): array
    {
        return ['id' => (string) $user->id, 'email' => $user->email, 'status' => $user->status];
    }
}
