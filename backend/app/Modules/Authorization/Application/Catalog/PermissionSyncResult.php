<?php

namespace App\Modules\Authorization\Application\Catalog;

/**
 * What one permission sync changed, by permission code.
 */
final readonly class PermissionSyncResult
{
    /**
     * @param  list<string>  $created  new in the catalog
     * @param  list<string>  $updated  module or description changed
     * @param  list<string>  $deprecated  no longer in the catalog
     * @param  list<string>  $restored  back in the catalog after being deprecated
     * @param  int  $defaultGrants  grants of the new permissions added to existing Admin and Member roles
     */
    public function __construct(
        public array $created = [],
        public array $updated = [],
        public array $deprecated = [],
        public array $restored = [],
        public int $defaultGrants = 0,
    ) {}

    public function changedNothing(): bool
    {
        return $this->created === [] && $this->updated === [] && $this->deprecated === [] && $this->restored === [];
    }
}
