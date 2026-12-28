<?php

declare(strict_types=1);

use Tests\TestCase;

/*
| Feature and contract tests boot the Laravel application; unit and arch tests do not.
| Database tests run against MySQL 8.4 (03 D9): never SQLite.
*/
pest()->extend(TestCase::class)->in('Feature', 'Contract', 'Isolation');
