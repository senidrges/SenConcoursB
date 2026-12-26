<?php

namespace App\Enums;

/**
 * Un centre créé en libre-service reste invisible des candidats tant que le
 * super admin ne l'a pas validé. Distinct de `is_active`.
 */
enum CompanyValidationStatus: string
{
    case Pending = 'pending';
    case Validated = 'validated';
    case Rejected = 'rejected';
}
