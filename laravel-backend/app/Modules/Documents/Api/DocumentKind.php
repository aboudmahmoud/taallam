<?php

declare(strict_types=1);

namespace App\Modules\Documents\Api;

/** Contract schema DocumentKind: the papers an institution may lay out itself. */
enum DocumentKind: string
{
    case Exam = 'EXAM';
    case AnswerKey = 'ANSWER_KEY';
    case Rubric = 'RUBRIC';
    case BubbleSheet = 'BUBBLE_SHEET';
    case SeatingPlan = 'SEATING_PLAN';
    case HallList = 'HALL_LIST';
    case ReportCard = 'REPORT_CARD';
    case Transcript = 'TRANSCRIPT';
    case ReceiptA4 = 'RECEIPT_A4';
    case Receipt80mm = 'RECEIPT_80MM';
    case Invoice = 'INVOICE';
    case IdCard = 'ID_CARD';
    case Certificate = 'CERTIFICATE';
    case Statement = 'STATEMENT';
    case Payslip = 'PAYSLIP';
}
