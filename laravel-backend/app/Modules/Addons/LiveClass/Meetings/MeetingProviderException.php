<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Meetings;

use RuntimeException;

/** The provider could not be reached or refused (Kotlin `MeetingProviderException`). */
final class MeetingProviderException extends RuntimeException {}
