<?php

return [

    /*
    | Root domain of the workspaces: "acme.<base_domain>" selects the tenant with slug "acme".
    | Empty disables the subdomain strategy (only the X-Tenant-ID header selects a tenant).
    */
    'base_domain' => env('BASE_DOMAIN'),

    /*
    | Disk of TenantStorage and GlobalStorage (a name from config/filesystems.php). Empty uses the default disk.
    */
    'storage_disk' => env('TENANT_STORAGE_DISK'),

];
