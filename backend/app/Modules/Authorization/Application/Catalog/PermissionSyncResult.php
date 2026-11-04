<?php

namespace App\Modules\Authorization\Application\Catalog;

/**
 * What one permission sync changed, by permission code.
 */
final readonly class PermissionSyncResult
{
    /**
     * @param  list<string>  $created  new in the catalog; built-in roles receive their defaults for these (P1-10.2)
     * @param  list<string>  $updated  module or description changed
     * @param  list<string>  $deprecated  no longer in the catalog
     * @param  list<string>  $restored  back in the catalog after being deprecated
     */
    public function __construct(
        public array $created = [],
        public array $updated = [],
        public array $deprecated = [],
        public array $restored = [],
    ) {}

    public function changedNothing(): bool
    {
        return $this->created === [] && $this->updated === [] && $this->deprecated === [] && $this->restored === [];
    }
}
