<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * A security notice sent to an account's PREVIOUS address once its email has
 * been changed, so the owner hears about it even if someone else made the
 * change. The new address is shown masked; the account's own language is
 * set by the sender (the old address is not a user, so it has no preference).
 */
class EmailAddressChanged extends Notification implements ShouldQueue
{
    use Queueable;

    /** The character that hides the middle of the new address. */
    public const string MASK = '•';

    public function __construct(
        public readonly string $name,
        public readonly string $newEmail,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $site = ['site' => config('app.name')];

        return (new MailMessage)
            ->subject(__('The email address on your :site account was changed', $site))
            ->greeting(__('Hello :name,', ['name' => $this->name]))
            ->line(__('The email address on your :site account was changed. Your account now uses :email, and this address will no longer receive its emails.', $site + ['email' => $this->maskedEmail()]))
            ->line(__('If you made this change, there is nothing more to do.'))
            ->line(__('If you did not make this change, someone else may have access to your account. Contact the site administrator straight away so the change can be undone and your account secured.'));
    }

    /**
     * The new address with the middle of its name hidden (a•••e@example.com),
     * wrapped in a direction isolate so it reads left to right inside Arabic.
     */
    public function maskedEmail(): string
    {
        [$local, $domain] = array_pad(explode('@', $this->newEmail, 2), 2, '');
        $length = mb_strlen($local);
        $masked = $length > 2
            ? Str::mask($local, self::MASK, 1, $length - 2)
            : Str::mask($local, self::MASK, min(1, $length));

        return "\u{2068}".$masked.($domain === '' ? '' : '@'.$domain)."\u{2069}";
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['email' => $this->maskedEmail()];
    }
}
