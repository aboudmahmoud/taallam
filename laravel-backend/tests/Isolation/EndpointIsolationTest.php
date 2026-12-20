<?php

declare(strict_types=1);

namespace Tests\Isolation;

use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\Academic\People;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Documents\FakePdfEngine;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Isolation\EndpointCrawler;
use Tests\Support\RefreshDatabase;

/*
| Endpoints × tenants (P13-T01, 03 §5.1 L7): the owner of school A calls every API operation with school B's ids, in the
| path and in bodies built from the contract. Nothing of B may show, change, or be referred to from A, and no call may crash.
*/

uses(RefreshDatabase::class);

const ISO_FEATURES = ['transport', 'library', 'inventory', 'hr', 'canteen', 'events', 'certificates', 'forms', 'liveclass', 'tutoring', 'chat', 'ai', 'nursery', 'support', 'university'];
const ISO_MARKER = 'ZZB-سر-المدرسة-ب';

/** School B with data in the core modules and in every add-on, named with a text only B holds. */
function isoSchoolB(CapturingOtpSender $otp): AddonSchool
{
    $b = AddonSchool::make('iso-b', 1301, $otp, ...ISO_FEATURES);
    $t = test();
    $secret = People::createStudent($b->s, ISO_MARKER.' طالب');
    People::enroll($b->s, $secret, 'G1-A', $b->today->subDays(10)->toDateString());
    $money = ['amountMinor' => 1_000, 'currency' => 'EGP'];
    $calls = [
        ['/api/v1/addons/library/items', ['title' => ISO_MARKER.' كتاب', 'copies' => [['barcode' => 'B-1']]]],
        ['/api/v1/addons/inventory/products', ['sku' => 'B-SKU', 'name' => ['ar' => ISO_MARKER.' منتج'], 'category' => 'FOOD', 'price' => $money]],
        ['/api/v1/addons/events', ['kind' => 'TRIP', 'title' => ['ar' => ISO_MARKER.' رحلة'], 'startsAt' => now()->addDays(9)->toIso8601ZuluString(), 'audienceClassIds' => [$b->s->classes['G1-A']]]],
        ['/api/v1/addons/forms', ['title' => ['ar' => ISO_MARKER.' نموذج'], 'fields' => [['key' => 'q', 'type' => 'TEXT', 'label' => ['ar' => 'سؤال']]]]],
        ['/api/v1/addons/certificates/templates', ['title' => ['ar' => ISO_MARKER.' شهادة'], 'body' => 'شهادة {{name}}', 'locale' => 'ar']],
        ['/api/v1/fee-items', ['code' => 'BTUI', 'name' => ['ar' => ISO_MARKER.' مصروفات'], 'kind' => 'TUITION']],
    ];
    foreach ($calls as [$uri, $body]) {
        $t->postJson($uri, $body, $b->owner)->assertCreated();
    }
    $t->postJson('/api/v1/announcements', ['title' => ['ar' => ISO_MARKER.' إعلان'], 'body' => ['ar' => 'تفاصيل'], 'audience' => ['classIds' => [$b->s->classes['G1-A']]]], [...$b->owner, 'Idempotency-Key' => (string) Str::uuid()]);

    return $b;
}

it('lets no school reach another through any endpoint', function (): void {
    FakePdfEngine::install();
    $otp = CapturingOtpSender::install();
    $b = isoSchoolB($otp);
    $a = AddonSchool::make('iso-a', 1302, $otp, ...ISO_FEATURES);

    $crawler = (new EndpointCrawler($a->owner, $a->tenantId, $b->tenantId, [ISO_MARKER]))->crawl();

    fwrite(STDERR, "crawled {$crawler->requests} requests: ".json_encode($crawler->statuses)."\n");
    expect($crawler->requests)->toBeGreaterThan(600)
        ->and($crawler->problems)->toBe([]);
})->group('isolation-crawl');

it('reports an endpoint that reads or writes past the tenant', function (): void {
    $otp = CapturingOtpSender::install();
    $b = AddonSchool::make('iso-b', 1301, $otp);
    $secret = People::createStudent($b->s, ISO_MARKER);
    $a = AddonSchool::make('iso-a', 1302, $otp);
    // The mistakes the crawl exists to catch: a raw query without the tenant, and an update by a foreign id.
    Route::middleware('api')->get('api/v1/_iso/leak', static fn () => response()->json(DB::table('people_student')->pluck('id')));
    Route::middleware('api')->post('api/v1/_iso/touch/{studentId}', static function (string $studentId) {
        DB::table('people_student')->where('id', $studentId)->update(['updated_at' => now()]);

        return response()->noContent();
    });

    $crawler = (new EndpointCrawler($a->owner, $a->tenantId, $b->tenantId, [ISO_MARKER]))
        ->crawl(static fn (RegisteredRoute $r): bool => str_starts_with($r->uri(), 'api/v1/_iso/'));

    expect(implode("\n", $crawler->problems))
        ->toContain('GET /api/v1/_iso/leak (200) shows tenant B ids')->toContain($secret)
        ->toContain('rows of tenant B changed in people_student');
});
