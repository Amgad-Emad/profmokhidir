<?php

namespace Tests\Feature\Notifications;

use App\Notifications\EmailAddressChanged;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmailAddressChangedTest extends TestCase
{
    #[Test]
    public function the_notice_is_queued_mail_that_shows_the_new_address_masked(): void
    {
        $notifiable = (new AnonymousNotifiable)->route('mail', 'owner@example.com');
        $notification = new EmailAddressChanged('Owner Name', 'someone.new@example.net');

        $this->assertInstanceOf(ShouldQueue::class, $notification);
        $this->assertSame(['mail'], $notification->via($notifiable));

        $mail = $notification->toMail($notifiable);
        $rendered = $mail->render()->toHtml();

        $this->assertSame('The email address on your '.config('app.name').' account was changed', $mail->subject);
        $this->assertNull($mail->actionUrl);
        $this->assertStringContainsString('Hello Owner Name,', $rendered);
        $this->assertStringContainsString('s•••••••••w@example.net', $rendered);
        $this->assertStringNotContainsString('someone.new@example.net', $rendered);
        $this->assertStringContainsString('If you did not make this change', $rendered);
        $this->assertStringContainsString('Contact the site administrator straight away', $rendered);
    }

    #[Test]
    public function short_addresses_are_masked_too(): void
    {
        $this->assertSame("\u{2068}a••e@example.net\u{2069}", (new EmailAddressChanged('X', 'anne@example.net'))->maskedEmail());
        $this->assertSame("\u{2068}a•@example.net\u{2069}", (new EmailAddressChanged('X', 'ab@example.net'))->maskedEmail());
    }

    #[Test]
    public function it_is_written_in_the_language_it_is_sent_in(): void
    {
        $notifiable = (new AnonymousNotifiable)->route('mail', 'owner@example.com');
        $notification = new EmailAddressChanged('مالك', 'someone.new@example.net');

        // The sender sets the locale; the notification system renders the mail inside it.
        app()->setLocale('ar');

        try {
            $html = $notification->toMail($notifiable)->render()->toHtml();
        } finally {
            app()->setLocale('en');
        }

        $this->assertStringContainsString('تم تغيير البريد الإلكتروني لحسابك في '.config('app.name'), $html);
        $this->assertStringContainsString('تواصل مع مسؤول الموقع فورًا', $html);
        $this->assertStringContainsString('s•••••••••w@example.net', $html);
    }
}
