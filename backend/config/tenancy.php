<?php

return [

    /*
    | Root domain of the workspaces: "acme.<base_domain>" selects the tenant with slug "acme".
    | Empty disables the subdomain strategy (only the X-Tenant-ID header selects a tenant).
    */
    'base_domain' => env('BASE_DOMAIN'),

];
