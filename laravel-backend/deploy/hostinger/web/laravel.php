<?php

declare(strict_types=1);

/*
 * Front door to the Ta'allam API, placed in the web app's subdomain folder next to index.html.
 * .htaccess sends /api/... and /.well-known/jwks.json here; the code itself stays outside public_html.
 * Change the path if the project was cloned elsewhere (see DEPLOY-HOSTINGER.ar.md).
 */
$backend = dirname(__DIR__, 2).'/taallam/laravel-backend';

require $backend.'/public/index.php';
