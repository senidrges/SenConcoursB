<?php

namespace App\Enums;

enum NotificationType: string
{
    case NewAnnouncement = 'new_announcement';
    case NewComment = 'new_comment';
    case CommentReply = 'comment_reply';
    case CommentLike = 'comment_like';
    case PaymentSubmitted = 'payment_submitted';
    case PaymentValidated = 'payment_validated';
    case PaymentRejected = 'payment_rejected';
    case PaymentExpired = 'payment_expired';
    case CompanyPendingValidation = 'company_pending_validation';
    case CompanyValidated = 'company_validated';
    case CompanyRejected = 'company_rejected';
}
