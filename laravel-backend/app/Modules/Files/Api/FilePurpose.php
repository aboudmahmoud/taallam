<?php

declare(strict_types=1);

namespace App\Modules\Files\Api;

enum FilePurpose: string
{
    case Document = 'DOCUMENT';
    case Content = 'CONTENT';
    case Submission = 'SUBMISSION';
    case Chat = 'CHAT';
    case Avatar = 'AVATAR';
    case Import = 'IMPORT';
    case Scan = 'SCAN';
    case ReceiptAttachment = 'RECEIPT_ATTACHMENT';
    case NurseryPhoto = 'NURSERY_PHOTO';
    case Generated = 'GENERATED';
}
