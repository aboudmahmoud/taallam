<?php

declare(strict_types=1);

namespace App\Platform\Http\Controllers;

use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Http\Problems\UnauthenticatedProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Security\PermissionMatcher;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** `GET /api/v1/jobs/{id}` (getJob, permission `authenticated`). */
final readonly class JobsController
{
    public const string VIEW_ANY = 'common:job:view-any';

    public function __construct(private JobService $jobs, private TenantContext $context) {}

    /**
     * A job is visible to the user who started it (results can contain personal data) and to
     * holders of `common:job:view-any`; to anyone else it does not exist (404).
     */
    public function show(string $id): JobView
    {
        $context = $this->context->current();
        if ($context?->userId === null) {
            throw new UnauthenticatedProblem;
        }
        if (! Str::isUuid($id)) {
            throw new BadRequestHttpException("Failed to convert 'id' with value: '{$id}'");
        }

        $job = $this->jobs->get(strtolower($id));
        if ($job->createdBy !== $context->userId && ! PermissionMatcher::anyMatches($context->permissions, self::VIEW_ANY)) {
            throw new NotFoundProblem('Job', $id);
        }

        return $job;
    }
}
