<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * The security headers every response carries (App\Http\Middleware\SecurityHeaders).
 *
 * A response that already sets one of them keeps its own value: the document streams
 * (DocumentViewer::streamHeaders()), the publication download and the chat attachments
 * send stricter ones.
 *
 * Framing is allowed from the site itself only, not refused outright: the dashboard's page
 * preview (Admin › Pages) and the colour preview draw the site's own pages in a frame.
 *
 * The policy carries no script-src or style-src: Alpine evaluates expressions at run time
 * and the layouts have inline scripts (the theme and language set before the first paint).
 * A full script policy is a later step (README, "Security headers").
 */
final class SecurityHeaders
{
    public const string CONTENT_TYPE_OPTIONS = 'X-Content-Type-Options';

    public const string REFERRER_POLICY = 'Referrer-Policy';

    public const string FRAME_OPTIONS = 'X-Frame-Options';

    public const string CONTENT_SECURITY_POLICY = 'Content-Security-Policy';

    public const string PERMISSIONS_POLICY = 'Permissions-Policy';

    public const string STRICT_TRANSPORT_SECURITY = 'Strict-Transport-Security';

    /** Removed from every response: it names the PHP version. */
    public const string POWERED_BY = 'X-Powered-By';

    public const string NOSNIFF = 'nosniff';

    public const string REFERRER = 'strict-origin-when-cross-origin';

    public const string SAME_ORIGIN = 'SAMEORIGIN';

    /** Same-origin frames only; no base tag, plugin or form pointing elsewhere. */
    public const string CSP = "frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self'";

    /**
     * Features no page uses. Fullscreen, autoplay and picture-in-picture stay available,
     * so the YouTube and Vimeo players (VideoEmbed::IFRAME_ALLOW) still work.
     */
    public const string PERMISSIONS = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()';

    /** One year; sent only over HTTPS in production. */
    public const string HSTS = 'max-age=31536000';

    /**
     * The headers set on every response that does not already carry them.
     *
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            self::CONTENT_TYPE_OPTIONS => self::NOSNIFF,
            self::REFERRER_POLICY => self::REFERRER,
            self::FRAME_OPTIONS => self::SAME_ORIGIN,
            self::CONTENT_SECURITY_POLICY => self::CSP,
            self::PERMISSIONS_POLICY => self::PERMISSIONS,
        ];
    }
}
