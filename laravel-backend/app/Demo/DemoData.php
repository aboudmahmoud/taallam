<?php

declare(strict_types=1);

namespace App\Demo;

use App\Modules\Identity\Users\PlatformOperator;
use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\TenancyApi;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/**
 * The demonstration institutions: a school, a nursery, a tutoring centre, a private tutor and a university. They are set up
 * the way a real one is: an operator onboards each from its type's template, then people and daily work are entered through
 * the public API. An institution that already exists is left alone.
 */
final class DemoData
{
    /** @var array<string, array{0: string, 1: string, 2: string, 3: InstitutionType, 4: class-string<DemoPlace>, 5: list<string>}> */
    private const array PLACES = [
        'demo' => ['مدرسة النور الخاصة', 'Al Nour Private School', '+201000000000', InstitutionType::School, DemoSchool::class,
            ['transport', 'library', 'inventory', 'hr', 'canteen', 'events', 'certificates', 'forms', 'liveclass', 'tutoring']],
        'demo-tutor' => ['أ. محمود حلمي — رياضيات', 'Mr Mahmoud Helmy — Maths', DemoTutor::PHONE, InstitutionType::Tutoring, DemoTutor::class, ['tutoring']],
        'demo-center' => ['مركز التفوق', 'Excellence Center', '+201000000200', InstitutionType::Tutoring, DemoCenter::class, ['tutoring', 'forms']],
        'demo-university' => ['جامعة المستقبل التجريبية', 'Future Demo University', '+201000000300', InstitutionType::University, DemoUniversity::class, ['university', 'library', 'events', 'certificates']],
        'demo-nursery' => ['حضانة البراعم', 'Buds Nursery', '+201000000100', InstitutionType::Nursery, DemoNursery::class, ['nursery', 'events', 'forms', 'hr']],
    ];

    private const array OWNERS = [
        'demo' => 'د. شريف النوري', 'demo-tutor' => 'أ. محمود حلمي', 'demo-center' => 'أ. أشرف سلام', 'demo-university' => 'د. سلمى رضوان', 'demo-nursery' => 'أ. هبة رشاد',
    ];

    /** @var list<string> parts that could not be filled in, with the reason */
    public array $problems = [];

    public int $calls = 0;

    public function __construct(private readonly Application $app) {}

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::PLACES);
    }

    /**
     * @param  list<string>  $codes
     * @param  Closure(string): void  $say
     * @return list<string> the institutions made now
     */
    public function seed(array $codes, bool $small, Closure $say): array
    {
        $now = CarbonImmutable::now();
        $made = [];
        try {
            foreach (array_values(array_intersect(self::codes(), $codes)) as $code) {
                if ($this->app->make(TenancyApi::class)->findTenantIdByCode($code) !== null) {
                    $say("{$code}: already there");

                    continue;
                }
                $say($code);
                $api = $this->app->make(DemoApi::class);
                [$ar, $en, $phone, $type, $class, $features] = self::PLACES[$code];
                // The institution opened when its school year did; the platform was there before every one of them.
                $first = static fn (int $month): CarbonImmutable => (CarbonImmutable::create($now->month >= $month ? $now->year : $now->year - 1, $month, 1, 6) ?? $now)->min($now);
                $opened = $first($type === InstitutionType::Tutoring ? 8 : 9);
                $api->at($first(8)->min($opened));
                $id = $this->operator($api);
                $api->at($opened);
                $operator = $api->token(TenancyApi::PLATFORM_CODE, $id);
                $plan = $api->get($operator, '/platform/plans')->idsBy('key')['complete'];
                $job = $api->job($operator, $api->post($operator, '/platform/tenants', [
                    'code' => $code, 'name' => ['ar' => $ar, 'en' => $en], 'institutionType' => $type->value, 'ownerName' => self::OWNERS[$code],
                    'ownerPhone' => $phone, 'planId' => $plan,
                ]));
                $api->call('PUT', '/platform/tenants/'.$job->text('result.tenantId').'/feature-flags', $operator, array_fill_keys($features, true));
                $api->deliver();
                $place = new $class($api, $code, $this->ownerOf($api, $code) ?? throw new RuntimeException("{$code} has no owner"), $now, $small, $say, 1_010_000_000 + (int) array_search($code, self::codes(), true) * 10_000_000);
                $place->fill();
                $api->at($now);
                $api->deliver();
                array_push($this->problems, ...array_map(static fn (string $p): string => "{$code}: {$p}", $place->problems));
                $this->calls += $api->calls;
                $made[] = $code;
            }
        } finally {
            CarbonImmutable::setTestNow();
        }

        return $made;
    }

    /** An operator who was one already then. The one of platform:bootstrap may have started only today. */
    private function operator(DemoApi $api): string
    {
        foreach (['+201000000900', '+201000000901'] as $phone) {
            $id = $this->ownerOf($api, TenancyApi::PLATFORM_CODE);
            if ($id !== null) {
                return $id;
            }
            $this->app->make(PlatformOperator::class)->ensure('مشغّل المنصة', $phone);
            $api->deliver();
        }

        return $this->ownerOf($api, TenancyApi::PLATFORM_CODE) ?? throw new RuntimeException('The platform has no operator');
    }

    /** The owner as the stage sign-in screen offers it. */
    private function ownerOf(DemoApi $api, string $code): ?string
    {
        foreach ($api->call('GET', '/public/sign-in-mode', null)->items('accounts') as $a) {
            if ($a->text('tenantCode') === $code && $a->text('roleKey') === 'owner') {
                return $a->text('userId');
            }
        }

        return null;
    }
}
