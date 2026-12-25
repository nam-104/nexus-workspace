<?php

namespace App\Modules\Work\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;

/**
 * Somebody mentioned in a comment, by their tenant membership. The key is (tenant_id, comment_id, tenant_user_id).
 *
 * @property string $tenant_id
 * @property string $comment_id
 * @property string $tenant_user_id
 * @property Carbon $created_at
 * @property string|null $user_id the user of the membership, only on a mention read by withPeople (no column)
 */
class CommentMention extends Model
{
    use BelongsToTenant;

    protected $table = 'comment_mentions';

    public $incrementing = false;

    public $timestamps = false;

    /** tenant_id comes from the current tenant (BelongsToTenant), never from input. */
    protected $fillable = ['comment_id', 'tenant_user_id'];

    protected $casts = ['created_at' => 'datetime'];

    /**
     * Mentions with the user id of the person, read through tenant_users in the same statement, whether or not they are
     * still in the tenant.
     *
     * @return Builder<static>
     */
    public static function withPeople(): Builder
    {
        return static::query()
            ->join('tenant_users', fn (JoinClause $join) => $join->on('tenant_users.id', '=', 'comment_mentions.tenant_user_id')->on('tenant_users.tenant_id', '=', 'comment_mentions.tenant_id'))
            ->select(['comment_mentions.*', 'tenant_users.user_id']);
    }

    /**
     * Updates and deletes address the row by its whole composite key (Eloquent knows a single key only).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        foreach (['tenant_id', 'comment_id', 'tenant_user_id'] as $column) {
            $query->where($column, $this->getOriginal($column) ?? $this->getAttribute($column));
        }

        return $query;
    }
}
