<?php

declare(strict_types=1);

return [

    /*
    | Classes (or namespaces, ending in "\") allowed to set the tenant context or call
    | SystemAccess::asSystem()/asPlatform() (03 §5.1 L6). Everything else gets SystemAccessDenied.
    | Add a module class here only after review, with an isolation test for its path.
    */
    'system_callers' => [
        'App\\Platform\\',
    ],

    /*
    | Queued jobs of these namespaces must be TenantAware or #[SystemJob] (P01-T05).
    */
    'checked_job_namespaces' => [
        'App\\',
    ],

];
