<?php

namespace App\Modules\Identity\Infrastructure\Services;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\UserDirectory;
use Illuminate\Support\Facades\Hash;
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

    public function findById(string $id): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $user = User::query()->find($id);

        return $user === null ? null : $this->describe($user);
    }

    public function hasChosenPassword(string $id): bool
    {
        return Str::isUuid($id) && User::query()->whereKey($id)->whereNotNull('password_set_at')->exists();
    }

    public function chooseInitialPassword(string $id, string $password): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }

        // One statement with the condition in it. The update bypasses the model, so the hash is made here, with the same
        // settings the model's cast uses.
        return User::query()->whereKey($id)->whereNull('password_set_at')->update([
            'password_hash' => Hash::make($password),
            'password_set_at' => now(),
        ]) === 1;
    }

    /**
     * @return array{id: string, email: string, status: string}
     */
    private function describe(User $user): array
    {
        return ['id' => (string) $user->id, 'email' => $user->email, 'status' => $user->status];
    }
}
