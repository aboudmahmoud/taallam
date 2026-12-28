<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Controllers;

use App\Modules\People\Api\StudentSummary;
use App\Modules\People\IdCards\IdCardService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Student ID cards (Kotlin `PeopleController.idCard` / `verify`). */
final readonly class IdCardsController
{
    public function __construct(private IdCardService $cards, private TenantContext $context) {}

    /** Without format (or format=JSON) the card data; PDF is a printable CR80 card; PNG the digital card. */
    public function show(Request $request, string $id): Response
    {
        $id = Binding::uuid($id);
        $format = $request->query('format');
        $locale = $this->context->require()->locale;

        return match (strtoupper(is_string($format) ? $format : 'JSON')) {
            'JSON' => response()->json($this->cards->data($id)),
            'PDF' => response($this->cards->pdf($id, $locale), 200, [
                'Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"id-card-{$id}.pdf\"", 'Cache-Control' => 'private, no-store',
            ]),
            'PNG' => response($this->cards->png($id, $locale), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store']),
            default => throw new DomainProblem('unsupported-format', 'The ID card is available as JSON, PDF or PNG'),
        };
    }

    public function verify(Request $request): StudentSummary
    {
        return $this->cards->verify(Binding::string(Binding::object($request->json()->all())['payload'] ?? null));
    }
}
