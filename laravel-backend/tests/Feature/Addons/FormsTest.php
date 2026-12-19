<?php

declare(strict_types=1);

/* Port of FormsIT (AT-12.x): one answer per person, and an anonymous answer leads back to nobody. */

use Illuminate\Support\Facades\DB;
use Tests\Support\Academic\People;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps an anonymous survey anonymous and a named form named', function (): void {
    $a = AddonSchool::make('ad-forms', 1208, CapturingOtpSender::install(), 'forms');
    $fields = [
        ['key' => 'score', 'type' => 'RATING', 'label' => AddonSchool::name('تقييمك', 'Your rating'), 'required' => true],
        ['key' => 'how', 'type' => 'SINGLE', 'label' => AddonSchool::name('كيف عرفتنا'), 'options' => [AddonSchool::name('صديق', 'A friend'), AddonSchool::name('إعلان', 'An ad')]],
        ['key' => 'note', 'type' => 'TEXTAREA', 'label' => AddonSchool::name('ملاحظات')],
    ];
    $survey = $this->postJson('/api/v1/addons/forms', [
        'kind' => 'SURVEY', 'title' => AddonSchool::name('رضا أولياء الأمور'), 'anonymous' => true, 'audience' => ['PARENT'], 'fields' => $fields,
    ], $a->owner)->assertCreated()->json('id');
    $this->postJson('/api/v1/addons/forms', ['title' => AddonSchool::name('x'), 'fields' => [['key' => 'f', 'type' => 'FILE', 'label' => AddonSchool::name('ملف')]], 'anonymous' => true], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'anonymous-file');
    $answer = fn (string $form, array $token, array $answers) => $this->postJson("/api/v1/addons/forms/{$form}/responses", ['answers' => $answers], $token);
    $answer($survey, $a->parent, ['how' => 0])->assertStatus(422)->assertJsonPath('code', 'required');
    $answer($survey, $a->parent, ['score' => 9])->assertStatus(422)->assertJsonPath('code', 'invalid-answer');
    $answer($survey, $a->parent, ['score' => 5, 'how' => 0, 'note' => 'شكرًا', 'extra' => 'x'])->assertCreated();
    $answer($survey, $a->parent, ['score' => 1])->assertStatus(409)->assertJsonPath('code', 'already-answered');
    $listed = $this->getJson('/api/v1/addons/forms', $a->parent)->assertOk()->json();
    expect($listed)->toHaveCount(1)->and($listed[0]['answered'])->toBeTrue()->and($listed[0]['responses'])->toBeNull();
    $this->getJson("/api/v1/addons/forms/{$survey}/responses", $a->parent)->assertForbidden();
    $this->getJson("/api/v1/addons/forms/{$survey}/responses", $a->owner)->assertStatus(422)->assertJsonPath('code', 'too-few-responses');

    // Nothing stored names the parent.
    $parentUser = (string) $this->getJson('/api/v1/auth/me', $a->parent)->assertOk()->json('user.id');
    $stored = json_encode([
        DB::table('addon_forms_response')->get()->all(), DB::table('addon_forms_participation')->get()->all(),
        DB::table('audit_audit_event')->where('action', 'like', 'forms.response%')->get()->all(),
    ], JSON_UNESCAPED_UNICODE);
    expect($stored)->toContain('شكرًا')->not->toContain($parentUser)->not->toContain('extra');

    foreach (range(2, 5) as $i) {
        $child = People::createStudent($a->s, "طفل {$i}");
        People::enroll($a->s, $child, 'G1-B', $a->today->subDays(5)->toDateString());
        $this->postJson("/api/v1/students/{$child}/guardians", [
            'guardian' => ['fullName' => ['ar' => "ولي أمر {$i}"], 'phone' => "+20101208000{$i}"], 'relation' => 'FATHER', 'isPrimary' => true,
        ], $a->owner)->assertCreated();
        $answer($survey, $a->signIn("+20101208000{$i}"), ['score' => 3, 'how' => 1])->assertCreated();
    }
    $report = $this->getJson("/api/v1/addons/forms/{$survey}/responses", $a->owner + ['Accept-Language' => 'en'])->assertOk();
    expect($report->json('rows'))->toHaveCount(5)
        ->and(array_column($report->json('columns'), 'key'))->toBe(['score', 'how', 'note'])
        ->and($report->json('totals.score'))->toEqual(3.4)
        ->and(array_column($report->json('rows'), 'how'))->toContain('A friend', 'An ad');
    $xlsx = $this->get("/api/v1/addons/forms/{$survey}/responses?format=XLSX", $a->owner)->assertOk();
    expect(substr((string) $xlsx->getContent(), 0, 2))->toBe('PK');

    // A named form shows who answered; once closed it takes no more answers.
    $form = $this->postJson('/api/v1/addons/forms', ['title' => AddonSchool::name('تحديث البيانات'), 'fields' => $fields], $a->owner)->assertCreated()->json('id');
    $answer($form, $a->parent, ['score' => 4])->assertCreated();
    expect($this->getJson("/api/v1/addons/forms/{$form}/responses", $a->owner)->assertOk()->json('rows.0._name'))->toBe('والدة ليلى');
    $this->postJson("/api/v1/addons/forms/{$form}/close", [], $a->owner)->assertOk()->assertJsonPath('open', false);
    $answer($form, $a->owner, ['score' => 4])->assertStatus(409)->assertJsonPath('code', 'form-closed');
});
