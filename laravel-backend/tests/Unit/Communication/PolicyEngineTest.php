<?php

declare(strict_types=1);

use App\Modules\Communication\Chat\PolicyEngine;
use App\Modules\Communication\Chat\Profanity;

/* Kotlin PolicyEngineTest and ProfanityTest. */

function schoolTime(int $h, int $m = 0): int
{
    return $h * 3600 + $m * 60;
}

it('keeps students from messaging each other directly but lets them share a group', function (): void {
    $p = PolicyEngine::defaults();
    $d = PolicyEngine::direct($p, 'student', ['student'], schoolTime(12));
    expect($d->allowed)->toBeFalse()->and($d->reason)->toBe('chat-direct-not-allowed')
        ->and(PolicyEngine::group($p, 'student', ['student'], schoolTime(12))->allowed)->toBeTrue();
});

it('lets a student write to a teacher in school hours only, supervised', function (): void {
    $p = PolicyEngine::defaults();
    $day = PolicyEngine::direct($p, 'student', ['teacher'], schoolTime(16, 30));
    expect($day->allowed)->toBeTrue()->and($day->supervised)->toBeTrue();
    // 23:00 falls in the students' quiet hours as well as outside the rule's window.
    expect(PolicyEngine::direct($p, 'student', ['teacher'], schoolTime(23))->reason)->toBe('chat-quiet-hours')
        ->and(PolicyEngine::direct($p, 'student', ['teacher'], schoolTime(21, 30))->reason)->toBe('chat-outside-hours');
});

it('lets a parent write to a teacher until nine in the evening', function (): void {
    $p = PolicyEngine::defaults();
    expect(PolicyEngine::direct($p, 'parent', ['teacher'], schoolTime(20, 59))->allowed)->toBeTrue()
        ->and(PolicyEngine::direct($p, 'parent', ['teacher'], schoolTime(23))->reason)->toBe('chat-outside-hours')
        // Quiet hours are for students only.
        ->and(PolicyEngine::canPostNow($p, 'parent', schoolTime(23))->allowed)->toBeTrue()
        ->and(PolicyEngine::canPostNow($p, 'student', schoolTime(23))->reason)->toBe('chat-quiet-hours');
});

it('lets staff talk freely and supervises teacher-to-student chats', function (): void {
    $p = PolicyEngine::defaults();
    $d = PolicyEngine::direct($p, 'teacher', ['teacher'], schoolTime(2));
    expect([$d->allowed, $d->supervised, $d->reason])->toBe([true, false, null])
        ->and(PolicyEngine::direct($p, 'teacher', ['student'], schoolTime(12))->supervised)->toBeTrue()
        ->and(PolicyEngine::direct($p, 'owner', ['student'], schoolTime(12))->supervised)->toBeFalse();
});

it('says no without a rule and blocks everything when disabled', function (): void {
    $p = PolicyEngine::defaults();
    $d = PolicyEngine::direct($p, 'parent', ['student'], schoolTime(12));
    expect([$d->allowed, $d->reason])->toBe([false, 'chat-policy-denied'])
        ->and(PolicyEngine::direct([...$p, 'enabled' => false], 'owner', ['teacher'], schoolTime(12))->reason)->toBe('chat-disabled');
});

it('lets windows cross midnight', function (): void {
    expect(PolicyEngine::within('21:00', '07:00', schoolTime(23)))->toBeTrue()
        ->and(PolicyEngine::within('21:00', '07:00', schoolTime(6, 59)))->toBeTrue()
        ->and(PolicyEngine::within('21:00', '07:00', schoolTime(7)))->toBeFalse()
        ->and(PolicyEngine::within('07:00', '21:00', schoolTime(21)))->toBeFalse()
        ->and(PolicyEngine::within(null, null, 0))->toBeTrue();
});

it('reports invalid documents field by field', function (): void {
    $p = PolicyEngine::defaults();
    $bad = [...$p, 'retentionDays' => 7, 'profanityAction' => 'DROP',
        'rules' => [['senderRole' => '', 'recipientRole' => 'teacher', 'allowed' => true, 'supervised' => false, 'directAllowed' => true, 'fromTime' => '25:00', 'toTime' => null]]];
    expect(PolicyEngine::problems($bad))->toMatchArray(['retentionDays' => 'too-short', 'profanityAction' => 'invalid', 'rules[0]' => 'role-required', 'rules[0].fromTime' => 'invalid-time'])
        ->and(PolicyEngine::problems($p))->toBe([]);
});

it('catches words with tashkeel, letter variants, repeats and attached particles', function (): void {
    expect(Profanity::find('أنت غَبِيٌّ جدا', []))->toBe(['غبي'])
        ->and(Profanity::find('يا غبيييي', []))->toBe(['غبي'])
        ->and(Profanity::find('والغبي ذهب', []))->toBe(['غبي'])
        ->and(Profanity::find('قال للغبي', []))->toBe(['غبي'])
        ->and(Profanity::find('You are STUPID', []))->toBe(['stupid'])
        ->and(Profanity::find('please shut up now', []))->toBe(['shut up']);
});

it('leaves ordinary words alone', function (): void {
    expect(Profanity::find('الكلبشة والحيوانات في حديقة الحيوان', []))->toBe(['حيوان'])
        ->and(Profanity::find('مرحبا يا أستاذ، عندي سؤال في الواجب', []))->toBe([])
        ->and(Profanity::find('وصلت', []))->toBe([]);
});

it('extends the list with school terms and masks with the same length', function (): void {
    expect(Profanity::find('هذا سخيف', ['سخيف']))->toBe(['سخيف'])
        ->and(Profanity::mask('أنت غبي يا صاحبي', []))->toBe('أنت *** يا صاحبي');
});
