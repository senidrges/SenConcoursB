<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $manager;

    private User $candidat;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->company = Company::factory()->create();
        $this->manager = User::factory()->managerOf($this->company)->create();
        $this->candidat = User::factory()->inscribedIn($this->company)->create();
    }

    public function test_new_announcement_notifies_inscribed_candidates(): void
    {
        $this->actingAs($this->manager)->postJson('/api/v1/announcements', [
            'company_id' => $this->company->id,
            'title' => 'Résultats',
            'content' => 'Les résultats sont disponibles.',
        ])->assertCreated()->assertJsonPath('author.id', $this->manager->id);

        $this->assertDatabaseHas('notifications', ['user_id' => $this->candidat->id, 'type' => 'new_announcement']);
        $this->assertDatabaseMissing('notifications', ['user_id' => $this->manager->id]);
    }

    public function test_candidate_cannot_publish(): void
    {
        $this->actingAs($this->candidat)->postJson('/api/v1/announcements', [
            'company_id' => $this->company->id,
            'content' => 'Spam',
        ])->assertForbidden();
    }

    public function test_feed_reports_likes_and_comments(): void
    {
        $announcement = Announcement::factory()->create(['company_id' => $this->company->id, 'author_id' => $this->manager->id]);

        $this->actingAs($this->candidat)->postJson("/api/v1/announcements/{$announcement->id}/like")
            ->assertJsonPath('liked', true);
        $this->actingAs($this->candidat)->postJson("/api/v1/announcements/{$announcement->id}/comments", ['content' => 'Merci !'])
            ->assertCreated();

        $this->actingAs($this->candidat)->getJson("/api/v1/announcements?company_id={$this->company->id}")
            ->assertOk()
            ->assertJsonPath('0.likes_count', 1)
            ->assertJsonPath('0.comments_count', 1)
            ->assertJsonPath('0.is_liked_by_me', true);

        $this->actingAs($this->candidat)->postJson("/api/v1/announcements/{$announcement->id}/like")
            ->assertJsonPath('liked', false);
    }

    public function test_comments_are_threaded_and_replies_notify_the_parent_author(): void
    {
        $announcement = Announcement::factory()->create(['company_id' => $this->company->id, 'author_id' => $this->manager->id]);

        $parentId = $this->actingAs($this->candidat)
            ->postJson("/api/v1/announcements/{$announcement->id}/comments", ['content' => 'Question ?'])
            ->json('id');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->manager->id, 'type' => 'new_comment']);

        $this->actingAs($this->manager)->postJson("/api/v1/announcements/{$announcement->id}/comments", [
            'content' => 'Réponse.',
            'parent_id' => $parentId,
        ])->assertCreated();

        $this->assertDatabaseHas('notifications', ['user_id' => $this->candidat->id, 'type' => 'comment_reply']);

        $this->actingAs($this->candidat)->getJson("/api/v1/announcements/{$announcement->id}/comments")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonCount(1, '0.replies')
            ->assertJsonPath('0.replies.0.content', 'Réponse.');
    }

    public function test_notifications_can_be_read(): void
    {
        $this->actingAs($this->manager)->postJson('/api/v1/announcements', [
            'company_id' => $this->company->id,
            'content' => 'Info',
        ]);

        $this->actingAs($this->candidat)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('count', 1);
        $this->actingAs($this->candidat)->postJson('/api/v1/notifications/read-all')->assertNoContent();
        $this->actingAs($this->candidat)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('count', 0);
    }
}
