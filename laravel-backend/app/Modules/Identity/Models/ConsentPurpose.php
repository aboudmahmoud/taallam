<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

enum ConsentPurpose: string
{
    case Terms = 'TERMS';
    case ProfilePhoto = 'PROFILE_PHOTO';
    case Chat = 'CHAT';
    case Analytics = 'ANALYTICS';
    case AiFeatures = 'AI_FEATURES';
    case Marketing = 'MARKETING';
    case MedicalSharing = 'MEDICAL_SHARING';
    case Tutoring = 'TUTORING';
}
