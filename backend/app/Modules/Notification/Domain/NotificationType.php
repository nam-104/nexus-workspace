<?php

namespace App\Modules\Notification\Domain;

/** What a person can be notified of; the database holds the same list. */
enum NotificationType: string
{
    case TaskAssigned = 'task_assigned';
    case CommentMentioned = 'comment_mentioned';
    case TaskDue = 'task_due';
}
