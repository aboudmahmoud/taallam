<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

/** Contract enum Notification.category. */
enum NotificationCategory: string
{
    case Attendance = 'ATTENDANCE';
    case Grades = 'GRADES';
    case Homework = 'HOMEWORK';
    case Finance = 'FINANCE';
    case Appeals = 'APPEALS';
    case Schedule = 'SCHEDULE';
    case Announcement = 'ANNOUNCEMENT';
    case Chat = 'CHAT';
    case System = 'SYSTEM';
    case Nursery = 'NURSERY';
    case Tutoring = 'TUTORING';
    case Support = 'SUPPORT';
}
