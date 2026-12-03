<?php

namespace Tests\Feature;

use App\Models\InviteRequest;
use App\Services\InviteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * «اطلب دعوة الآن» on the signup page: a visitor without a code leaves a name,
 * an email and a phone number, and the owner answers it from /owner.
 */
class InviteRequestTest extends TestCase
{
    use DatabaseTransactions;

    public function test_visitor_can_request_an_invite(): void
    {
        $this->postJson(route('invite.requests.store'), [
            'name' => 'منى أحمد',
            'email' => 'Mona@Example.com',
            'phone' => '01012345678',
        ])->assertOk();

        $this->assertDatabaseHas('invite_requests', [
            'email' => 'mona@example.com',
            'status' => InviteRequest::STATUS_NEW,
        ]);
    }

    public function test_the_same_email_is_not_queued_twice(): void
    {
        $payload = ['name' => 'منى', 'email' => 'mona@example.com', 'phone' => '01012345678'];

        $this->postJson(route('invite.requests.store'), $payload)->assertOk();
        $this->postJson(route('invite.requests.store'), $payload)->assertOk();

        $this->assertSame(1, InviteRequest::where('email', 'mona@example.com')->count());
    }

    public function test_a_bad_phone_number_is_rejected(): void
    {
        $this->postJson(route('invite.requests.store'), [
            'name' => 'منى',
            'email' => 'mona@example.com',
            'phone' => 'abc',
        ])->assertStatus(422);

        $this->assertSame(0, InviteRequest::where('email', 'mona@example.com')->count());
    }

    public function test_signup_page_shows_the_request_button_while_invites_are_required(): void
    {
        app(InviteService::class)->setInviteOnly(true);

        $this->get('/signup')
            ->assertOk()
            ->assertSee('اطلب دعوة الآن', false)
            ->assertSee('inviteAskModal', false);
    }
}
