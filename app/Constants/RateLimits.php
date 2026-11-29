<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * Names of the named rate limiters registered in AppServiceProvider and the
 * limits they apply.
 */
final class RateLimits
{
    /** Community signups per IP address per hour. */
    public const string COMMUNITY_SIGNUP = 'community-signup';

    public const int COMMUNITY_SIGNUP_PER_HOUR = 5;

    /** Chat messages per member per minute (see ChatSettings::SEND_LIMIT_PER_MINUTE). */
    public const string CHAT_SEND = 'chat-send';

    /**
     * Upload requests per member per minute at the HTTP layer. Each staged file also
     * counts toward CHAT_SEND inside ChatAttachmentService, which is the real limit.
     */
    public const string CHAT_UPLOAD = 'chat-upload';

    public const int CHAT_UPLOAD_PER_MINUTE = 30;

    /** Analytics beacons per address per minute (a page view plus a few engagement beacons per page). */
    public const string ANALYTICS_COLLECT = 'analytics-collect';

    public const int ANALYTICS_COLLECT_PER_MINUTE = 60;

    /** The on-site document reader's byte streams: a page or two of reading per visitor. */
    public const string DOCUMENT_VIEW = 'document-view';

    public const int DOCUMENT_VIEW_PER_MINUTE = 30;

    /**
     * The account page's two forms (Fortify's profile-information and password routes),
     * which check the current password: a few tries per account and address per minute,
     * shared by both forms, so a borrowed session cannot guess the password there.
     * Registered in FortifyServiceProvider.
     */
    public const string ACCOUNT_UPDATE = 'account-update';

    public const int ACCOUNT_UPDATE_PER_MINUTE = 5;

    /** The Fortify route names ACCOUNT_UPDATE is added to. */
    public const array ACCOUNT_UPDATE_ROUTES = ['user-profile-information.update', 'user-password.update', 'password.confirm.store'];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::COMMUNITY_SIGNUP, self::CHAT_SEND, self::CHAT_UPLOAD, self::ANALYTICS_COLLECT, self::DOCUMENT_VIEW, self::ACCOUNT_UPDATE];
    }

    public static function chatSendKey(int $userId): string
    {
        return self::CHAT_SEND.':'.$userId;
    }
}
