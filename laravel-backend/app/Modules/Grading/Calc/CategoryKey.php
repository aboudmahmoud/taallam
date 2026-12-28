<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** A category of a grading scheme. */
enum CategoryKey: string
{
    case Classwork = 'CLASSWORK';
    case Homework = 'HOMEWORK';
    case Quiz = 'QUIZ';
    case Monthly = 'MONTHLY';
    case Midterm = 'MIDTERM';
    case Final = 'FINAL';
    case Behavior = 'BEHAVIOR';
    case Attendance = 'ATTENDANCE';
    case Project = 'PROJECT';
    case Custom = 'CUSTOM';
}
