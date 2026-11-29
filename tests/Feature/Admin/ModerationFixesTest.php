<?php

namespace Tests\Feature\Admin;

use App\Constants\AdminUx;
use App\Constants\CommunityStatus;
use App\Exceptions\CommunityApplicationException;
use App\Livewire\Admin\Community\Reports;
use App\Livewire\Admin\Tributes\Moderate;
use App\Models\AuditLog;
use App\Models\ChatChannel;
use App\Models\ChatMessage;
use App\Models\ChatReport;
use App\Models\Tribute;
use App\Models\User;
use App\Notifications\CommunityApplicationReviewed;
use App\Services\CommunityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Moderation does what it says: a suspension note is written for one member
 * only, members are never emailed an English stand-in note, a reinstated
 * member is told their membership is restored, errors name statuses in words,
 * and undoing a decline puts a tribute back exactly as it was.
 */
class ModerationFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->admin = User::factory()->admin()->create();
    }

    private function report(string $authorName): ChatReport
    {
        $author = User::factory()->member()->create(['name' => $authorName]);
        $channel = ChatChannel::query()->first() ?? ChatChannel::factory()->general()->create();
        $message = ChatMessage::factory()->for($channel, 'channel')->for($author, 'user')->create(['body' => 'A message']);

        return ChatReport::factory()->for($message, 'message')->for(User::factory()->member()->create(), 'reporter')->create(['reason' => 'Advertising']);
    }

    #[Test]
    public function a_suspension_note_never_carries_into_the_next_dialog(): void
    {
        $first = $this->report('First author');
        $second = $this->report('Second author');

        Livewire::actingAs($this->admin)->test(Reports::class)
            ->call('confirm', Reports::ACTION_SUSPEND, $first->getKey())
            ->set('note', 'Written about the first author')
            ->call('cancelConfirmation')
            ->assertSet('note', '')
            ->call('confirm', Reports::ACTION_SUSPEND, $second->getKey())
            ->assertSet('note', '');
    }

    #[Test]
    public function a_member_suspended_from_a_report_is_not_emailed_an_english_stand_in_note(): void
    {
        $report = $this->report('Yusuf Abdallah');
        $author = $report->message->user;

        Livewire::actingAs($this->admin)->test(Reports::class)
            ->call('confirm', Reports::ACTION_SUSPEND, $report->getKey())
            ->call('suspendAuthor')
            ->assertHasNoErrors();

        Notification::assertSentTo($author, CommunityApplicationReviewed::class, fn (CommunityApplicationReviewed $mail): bool => $mail->status === CommunityStatus::Suspended && $mail->note === null);
        // The context is kept for the audit log.
        $this->assertTrue(AuditLog::query()->get()->contains(fn (AuditLog $log): bool => str_contains(json_encode($log->meta), 'Suspended from a chat report.')));
    }

    #[Test]
    public function a_reinstated_member_is_told_their_membership_is_restored(): void
    {
        $member = User::factory()->suspendedMember()->create();

        app(CommunityService::class)->reinstate($member, $this->admin);

        Notification::assertSentTo($member, CommunityApplicationReviewed::class, function (CommunityApplicationReviewed $mail) use ($member): bool {
            $text = $mail->toMail($member)->subject.' '.implode(' ', $mail->lines());

            return $mail->reinstated && str_contains($text, 'restored') && ! str_contains($text, 'application has been approved');
        });
    }

    #[Test]
    public function an_impossible_change_names_the_statuses_in_words(): void
    {
        $message = CommunityApplicationException::invalidTransition(CommunityStatus::Approved, CommunityStatus::Rejected)->getMessage();

        $this->assertStringContainsString(mb_strtolower(CommunityStatus::Approved->label()), $message);
        $this->assertStringNotContainsString(' approved application', str_replace(mb_strtolower(CommunityStatus::Approved->label()), '', $message));
    }

    #[Test]
    public function undoing_a_decline_puts_the_featured_tribute_back_exactly(): void
    {
        $approver = User::factory()->editor()->create();
        $tribute = Tribute::factory()->featured()->create(['approved_by' => $approver->getKey(), 'approved_at' => '2026-01-02 10:00:00', 'published_at' => '2026-01-02 10:00:00']);
        $approvedBy = (int) $tribute->refresh()->approved_by;
        $this->assertGreaterThan(0, $approvedBy);

        $undo = null;
        $moderation = Livewire::actingAs($this->admin)->test(Moderate::class)
            ->call('decline', $tribute->getKey())
            ->assertDispatched(AdminUx::EVENT_TOAST, function (string $event, array $params) use (&$undo): bool {
                $undo = $params['undo'] ?? null;

                return $undo !== null;
            });

        $this->assertFalse($tribute->refresh()->isApproved());
        $this->assertFalse((bool) $tribute->is_featured);

        // The toast's Undo, as the browser calls it.
        $moderation->call($undo['method'], ...$undo['args']);

        $tribute->refresh();
        $this->assertTrue($tribute->isApproved());
        $this->assertTrue((bool) $tribute->is_featured, 'It is the frontispiece again');
        $this->assertSame($approvedBy, (int) $tribute->approved_by, 'The original approver is kept');
        $this->assertSame('2026-01-02 10:00:00', $tribute->approved_at->format('Y-m-d H:i:s'), 'It keeps its place in the book');
    }
}
