<?php

use App\Enums\InviteStatus;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\Register;
use App\Http\Controllers\InviteAcceptController;
use App\Http\Middleware\StartSession;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;

// ──────────────────────────────────────────────
// TSK-2026-0015 AC-001: Guest user accepts invitation
// ──────────────────────────────────────────────

test('guest clicking accept link is redirected to registration with the invite id in session', function () {
    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'newuser@example.com',
    ]);

    $response = $this->get(route('invite.accept', $token));

    $response->assertRedirect(Filament::getRegistrationUrl());

    expect(session('invite_id'))->toBe($invite->id)
        ->and(session('invite_token'))->toBeNull()
        ->and(session('invite_email'))->toBe('newuser@example.com');
});

// ──────────────────────────────────────────────
// TSK-2026-0015 AC-002: Existing user accepts matching invite
// ──────────────────────────────────────────────

test('logged-in user with matching email accepts invite when posting the confirmation', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'member@example.com',
    ]);

    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'member@example.com',
        'role' => OrganizationRole::Admin,
    ]);

    $this->actingAs($user)
        ->get(route('invite.accept', $token))
        ->assertOk();

    expect($invite->organization->hasMember($user))->toBeFalse();

    $this->actingAs($user)
        ->post(route('invite.accept.store', $token))
        ->assertRedirect();

    // User should now be a member of the invited organization
    expect($invite->organization->hasMember($user))->toBeTrue()
        ->and($invite->organization->getMemberRole($user))->toBe(OrganizationRole::Admin);

    // Invite should be marked as accepted
    expect($invite->fresh()->status)->toBe(InviteStatus::Accepted);
});

test('accepted user appears in organization tenants', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'tenant@example.com',
    ]);

    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'tenant@example.com',
    ]);

    $this->actingAs($user)
        ->post(route('invite.accept.store', $token));

    // User should now have 2 organizations: personal + invited
    $user->refresh();
    expect($user->organizations)->toHaveCount(2);
});

// ──────────────────────────────────────────────
// TSK-2026-0015 AC-003: Logged-in user with non-matching email
// ──────────────────────────────────────────────

test('logged-in user with different email is redirected with error', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'wrong@example.com',
    ]);

    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'correct@example.com',
    ]);

    $response = $this->actingAs($user)
        ->get(route('invite.accept', $token));

    $response->assertRedirect(Filament::getLoginUrl());

    // User should NOT be a member of the invited organization
    expect($invite->organization->hasMember($user))->toBeFalse();

    // Invite should still be pending
    expect($invite->fresh()->status)->toBe(InviteStatus::Pending);
});

// ──────────────────────────────────────────────
// TSK-2026-0015 AC-004: Invalid or expired token
// ──────────────────────────────────────────────

test('invalid token redirects to login with error', function () {
    $response = $this->get(route('invite.accept', 'totally-fake-token'));

    $response->assertRedirect(Filament::getLoginUrl());
});

test('expired invite redirects to login with error', function () {
    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'expired@example.com',
        'expires_at' => now()->subDay(),
    ]);

    $response = $this->get(route('invite.accept', $token));

    $response->assertRedirect(Filament::getLoginUrl());

    // Status should be auto-updated to expired
    expect($invite->fresh()->status)->toBe(InviteStatus::Expired);
});

test('revoked invite redirects to login with error', function () {
    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->revoked()->create([
        'email' => 'revoked@example.com',
    ]);

    $response = $this->get(route('invite.accept', $token));

    $response->assertRedirect(Filament::getLoginUrl());
});

test('already accepted invite redirects to login with error', function () {
    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->accepted()->create([
        'email' => 'accepted@example.com',
    ]);

    $response = $this->get(route('invite.accept', $token));

    $response->assertRedirect(Filament::getLoginUrl());
});

// ──────────────────────────────────────────────
// TSK-2026-0015 AC-005: Post-acceptance context
// ──────────────────────────────────────────────

test('accepted user can access the new organization dashboard', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'access@example.com',
    ]);

    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'access@example.com',
    ]);

    $this->actingAs($user)
        ->post(route('invite.accept.store', $token));

    // User should be able to access the invited org's dashboard
    $this->get(Filament::getUrl($invite->organization))
        ->assertOk();
});

// ──────────────────────────────────────────────
// Edge cases
// ──────────────────────────────────────────────

test('same invite cannot be accepted twice', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'double@example.com',
    ]);

    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'double@example.com',
    ]);

    // First acceptance
    $this->actingAs($user)
        ->post(route('invite.accept.store', $token));

    expect($invite->fresh()->status)->toBe(InviteStatus::Accepted);

    // Second attempt should fail (already accepted), on the page and on the POST
    $this->actingAs($user)
        ->get(route('invite.accept', $token))
        ->assertRedirect(Filament::getLoginUrl());

    $this->actingAs($user)
        ->post(route('invite.accept.store', $token))
        ->assertRedirect(Filament::getLoginUrl());

    expect($invite->organization->members()->whereKey($user->id)->count())->toBe(1);
});

test('invite with viewer role assigns viewer role on acceptance', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'viewer@example.com',
    ]);

    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->asViewer()->create([
        'email' => 'viewer@example.com',
    ]);

    $this->actingAs($user)
        ->post(route('invite.accept.store', $token));

    expect($invite->organization->getMemberRole($user))->toBe(OrganizationRole::Viewer);
});

// ──────────────────────────────────────────────
// SEC-13: the guest flow keeps the invite id, not the token
// ──────────────────────────────────────────────

test('a guest who opens the link and registers joins the organization', function () {
    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->asViewer()->create([
        'email' => 'new@example.com',
    ]);

    $this->get(route('invite.accept', $token))->assertRedirect(Filament::getRegistrationUrl());

    expect(session('invite_id'))->toBe($invite->id)
        ->and(session('invite_token'))->toBeNull();

    Livewire::test(Register::class)
        ->fillForm([
            'name' => 'New Person',
            'email' => 'new@example.com',
            'password' => 'password',
            'passwordConfirmation' => 'password',
            'accept_terms' => true,
        ])
        ->call('register')
        ->assertHasNoFormErrors();

    $user = User::query()->where('email', 'new@example.com')->sole();

    expect($invite->organization->getMemberRole($user))->toBe(OrganizationRole::Viewer)
        ->and($invite->fresh()->status)->toBe(InviteStatus::Accepted)
        ->and(session('invite_id'))->toBeNull();
});

test('an existing user who opens the link and logs in joins the organization', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'bob@example.com',
        'password' => 'password',
    ]);
    $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
        'email' => 'bob@example.com',
    ]);

    $this->get(route('invite.accept', $token))->assertRedirect(Filament::getLoginUrl());

    Livewire::test(Login::class)
        ->fillForm(['email' => 'bob@example.com', 'password' => 'password'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect($invite->organization->hasMember($user))->toBeTrue()
        ->and($invite->fresh()->status)->toBe(InviteStatus::Accepted);
});

test('the invite in the session is only accepted for its own email', function () {
    $eve = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'eve@example.com',
        'password' => 'password',
    ]);
    $invite = OrganizationInvite::factory()->create(['email' => 'bob@example.com']);

    $this->withSession(['invite_id' => $invite->id]);

    Livewire::test(Login::class)
        ->fillForm(['email' => 'eve@example.com', 'password' => 'password'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect($invite->organization->hasMember($eve))->toBeFalse()
        ->and($invite->fresh()->status)->toBe(InviteStatus::Pending)
        ->and(session('invite_id'))->toBeNull();
});

test('an expired invite in the session is not accepted at registration', function () {
    $invite = OrganizationInvite::factory()->expired()->create(['email' => 'late@example.com']);

    $this->withSession(['invite_id' => $invite->id]);

    Livewire::test(Register::class)
        ->fillForm([
            'name' => 'Late Person',
            'email' => 'late@example.com',
            'password' => 'password',
            'passwordConfirmation' => 'password',
            'accept_terms' => true,
        ])
        ->call('register')
        ->assertHasNoFormErrors();

    $user = User::query()->where('email', 'late@example.com')->sole();

    expect($invite->organization->hasMember($user))->toBeFalse();
});

test('a revoked invite in the session is not accepted at login', function (string $state) {
    $bob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'email' => 'bob@example.com',
        'password' => 'password',
    ]);
    $invite = OrganizationInvite::factory()->{$state}()->create(['email' => 'bob@example.com']);
    $status = $invite->status;

    $this->withSession(['invite_id' => $invite->id]);

    Livewire::test(Login::class)
        ->fillForm(['email' => 'bob@example.com', 'password' => 'password'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect($invite->organization->hasMember($bob))->toBeFalse()
        ->and($invite->fresh()->status)->toBe($status)
        ->and(session('invite_id'))->toBeNull();
})->with(['revoked' => ['revoked'], 'expired' => ['expired']]);

test('the invite in the session is only accepted for its own email at registration', function () {
    $invite = OrganizationInvite::factory()->create(['email' => 'bob@example.com']);

    $this->withSession(['invite_id' => $invite->id]);

    Livewire::test(Register::class)
        ->fillForm([
            'name' => 'Eve',
            'email' => 'eve@example.com',
            'password' => 'password',
            'passwordConfirmation' => 'password',
            'accept_terms' => true,
        ])
        ->call('register')
        ->assertHasNoFormErrors();

    $eve = User::query()->where('email', 'eve@example.com')->sole();

    expect($invite->organization->hasMember($eve))->toBeFalse()
        ->and($invite->fresh()->status)->toBe(InviteStatus::Pending)
        ->and(session('invite_id'))->toBeNull();
});

// ──────────────────────────────────────────────
// SEC-18: the invitation matches its user whatever the case
// ──────────────────────────────────────────────

describe('email case', function () {
    test('an invite matches a user stored with capitals', function () {
        $bob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'Bob@Example.com']);
        $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create(['email' => 'bob@example.com']);

        $this->actingAs($bob)->get(route('invite.accept', $token))->assertOk()->assertSee('Accept invitation');

        $this->actingAs($bob)->post(route('invite.accept.store', $token))->assertRedirect();

        expect($invite->organization->hasMember($bob))->toBeTrue()
            ->and($invite->fresh()->status)->toBe(InviteStatus::Accepted);
    });

    test('a guest registering from an invite in another case joins the organization', function () {
        $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create(['email' => 'new@example.com']);

        $this->get(route('invite.accept', $token))->assertRedirect(Filament::getRegistrationUrl());

        Livewire::test(Register::class)
            ->fillForm([
                'name' => 'New Person',
                'email' => 'New@Example.com',
                'password' => 'password',
                'passwordConfirmation' => 'password',
                'accept_terms' => true,
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $user = User::query()->where('email', 'new@example.com')->sole();

        expect($invite->organization->hasMember($user))->toBeTrue()
            ->and($invite->fresh()->status)->toBe(InviteStatus::Accepted);
    });

    test('a guest registering joins whatever the stored case of the invite', function () {
        $invite = OrganizationInvite::factory()->create(['email' => 'New@Example.com']);

        $this->withSession(['invite_id' => $invite->id]);

        Livewire::test(Register::class)
            ->fillForm([
                'name' => 'New Person',
                'email' => 'new@example.com',
                'password' => 'password',
                'passwordConfirmation' => 'password',
                'accept_terms' => true,
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        $user = User::query()->where('email', 'new@example.com')->sole();

        expect($invite->organization->hasMember($user))->toBeTrue();
    });

    test('a user who logs in joins through the session invite whatever the stored case of the invite', function () {
        $bob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'bob@example.com']);
        $invite = OrganizationInvite::factory()->create(['email' => 'Bob@Example.com']);

        $this->withSession(['invite_id' => $invite->id]);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'bob@example.com', 'password' => 'password'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        expect($invite->organization->hasMember($bob))->toBeTrue()
            ->and($invite->fresh()->status)->toBe(InviteStatus::Accepted);
    });

    test('a different address still does not match', function () {
        $rob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'rob@example.com']);
        $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create(['email' => 'bob@example.com']);

        $this->actingAs($rob)
            ->post(route('invite.accept.store', $token))
            ->assertRedirect(Filament::getLoginUrl());

        expect(collect(sentFilamentNotificationData())->pluck('body')->all())
            ->toContain('This invitation was sent to bob@example.com, but you are logged in as rob@example.com. Please log out and try again, or use the correct account.')
            ->and($invite->organization->hasMember($rob))->toBeFalse()
            ->and($invite->fresh()->status)->toBe(InviteStatus::Pending);
    });

    test('a guest opening an invite is sent to login when the user was stored with capitals', function () {
        User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'Bob@Example.com']);
        $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create(['email' => 'bob@example.com']);
        $usersBefore = User::query()->count();

        $this->get(route('invite.accept', $token))
            ->assertRedirect(Filament::getLoginUrl())
            ->assertSessionHas('status', 'Please login to accept your invitation.');

        expect(session('invite_id'))->toBe($invite->id)
            ->and(User::query()->count())->toBe($usersBefore);
    });

    test('a guest opening an invite stored with capitals is sent to login for a lower-case user', function () {
        User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'bob@example.com']);
        OrganizationInvite::factory()->withToken($token = Str::random(64))->create(['email' => 'Bob@Example.com']);

        $this->get(route('invite.accept', $token))->assertRedirect(Filament::getLoginUrl());
    });

    test('a guest opening an invite for a different address is still sent to registration', function () {
        User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'rob@example.com']);
        User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'bob@example.company']);
        OrganizationInvite::factory()->withToken($token = Str::random(64))->create(['email' => 'Bob@Example.com']);

        $this->get(route('invite.accept', $token))
            ->assertRedirect(Filament::getRegistrationUrl())
            ->assertSessionHas('status', 'Please register to accept your invitation.');
    });

    test('isFor ignores the case of either side', function () {
        $invite = OrganizationInvite::factory()->make(['email' => 'MiXed@Example.com']);

        expect($invite->isFor(User::factory()->make(['email' => 'mixed@example.com'])))->toBeTrue()
            ->and($invite->isFor(User::factory()->make(['email' => 'MIXED@EXAMPLE.COM'])))->toBeTrue()
            ->and($invite->isFor(User::factory()->make(['email' => 'other@example.com'])))->toBeFalse();
    });
});

// ──────────────────────────────────────────────
// SEC-17: accepting needs a click (POST); the link only shows a page
// ──────────────────────────────────────────────

describe('confirmation page and POST', function () {
    beforeEach(function () {
        $this->bob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'bob@example.com']);
        $this->olga = User::factory()->create(['name' => 'Olga Owner']);
        $this->acme = Organization::factory()->create(['name' => 'Acme']);
        $this->invite = OrganizationInvite::factory()->withToken($this->token = Str::random(64))->create([
            'organization_id' => $this->acme->id,
            'invited_by' => $this->olga->id,
            'email' => 'bob@example.com',
            'role' => OrganizationRole::Admin,
        ]);
    });

    test('an invitation whose inviter was deleted shows the page without a name', function () {
        $this->olga->delete();

        $this->actingAs($this->bob)
            ->get(route('invite.accept', $this->token))
            ->assertOk()
            ->assertSee('You have been invited to join Acme as Admin.')
            ->assertDontSee('invited you to join');

        expect(OrganizationInvite::query()->findOrFail($this->invite->id)->invited_by)->toBeNull();
    });

    test('opening the link shows the page and changes nothing', function () {
        $this->actingAs($this->bob)
            ->get(route('invite.accept', $this->token))
            ->assertOk()
            ->assertSee('Join Acme')
            ->assertSee('Olga Owner invited you to join Acme as Admin.')
            ->assertSee('Accept invitation')
            ->assertSee('Not now')
            ->assertSee('action="'.route('invite.accept.store', $this->token).'"', false);

        expect($this->acme->hasMember($this->bob))->toBeFalse()
            ->and($this->invite->fresh()->status)->toBe(InviteStatus::Pending);
    });

    test('posting accepts', function () {
        $this->actingAs($this->bob)
            ->post(route('invite.accept.store', $this->token))
            ->assertRedirect(Filament::getUrl($this->acme));

        expect($this->acme->getMemberRole($this->bob))->toBe(OrganizationRole::Admin)
            ->and($this->invite->fresh()->status)->toBe(InviteStatus::Accepted)
            ->and(collect(sentFilamentNotificationData())->pluck('title')->all())->toContain('Welcome to Acme!');
    });

    test('the POST route is guarded by the web group and auth, and the form carries a CSRF token', function () {
        $middleware = Route::getRoutes()->getByName('invite.accept.store')->gatherMiddleware();

        expect($middleware)->toContain('web', 'auth');

        $this->actingAs($this->bob)
            ->get(route('invite.accept', $this->token))
            ->assertSee('name="_token"', false);
    });

    test('a guest cannot post', function () {
        $this->post(route('invite.accept.store', $this->token))->assertRedirect(route('login'));

        expect($this->invite->fresh()->status)->toBe(InviteStatus::Pending);
    });

    test('posting for another email is refused', function () {
        $eve = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'eve@example.com']);

        $this->actingAs($eve)
            ->post(route('invite.accept.store', $this->token))
            ->assertRedirect(Filament::getLoginUrl());

        expect(collect(sentFilamentNotificationData())->pluck('body')->all())
            ->toContain('This invitation was sent to bob@example.com, but you are logged in as eve@example.com. Please log out and try again, or use the correct account.')
            ->and($this->acme->hasMember($eve))->toBeFalse()
            ->and($this->invite->fresh()->status)->toBe(InviteStatus::Pending);
    });

    test('posting an unusable invite is refused', function (string $state, string $message) {
        $token = $this->token;

        match ($state) {
            'revoked' => $this->invite->revoke(),
            'expired' => $this->invite->update(['expires_at' => now()->subDay()]),
            'accepted' => $this->invite->update(['status' => InviteStatus::Accepted]),
            default => $token = 'nope',
        };

        $this->actingAs($this->bob)
            ->post(route('invite.accept.store', $token))
            ->assertRedirect(Filament::getLoginUrl());

        expect(collect(sentFilamentNotificationData())->pluck('body')->all())->toContain($message)
            ->and($this->acme->hasMember($this->bob))->toBeFalse();
    })->with([
        'revoked' => ['revoked', 'This invitation has been revoked. Please contact the organization admin for a new invite.'],
        'expired' => ['expired', 'This invitation has expired. Please request a new invite from the organization admin.'],
        'accepted' => ['accepted', 'This invitation has already been accepted.'],
        'unknown' => ['unknown', 'This invitation link is invalid.'],
    ]);

    test('two acceptances at the same time attach once and neither fails', function () {
        $raced = false;
        $invite = $this->invite;
        $acme = $this->acme;
        $bob = $this->bob;

        DB::listen(function (QueryExecuted $query) use (&$raced, $invite, $acme, $bob): void {
            if ($raced || ! str_contains($query->sql, 'from "organization_invites"')) {
                return;
            }

            $raced = true;
            DB::table('organization_invites')->where('id', $invite->id)->update(['status' => InviteStatus::Accepted->value]);
            DB::table('organization_user')->insert([
                'organization_id' => $acme->id,
                'user_id' => $bob->id,
                'role' => OrganizationRole::Admin->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->actingAs($this->bob)
            ->post(route('invite.accept.store', $this->token))
            ->assertRedirect(Filament::getLoginUrl());

        $sent = collect(sentFilamentNotificationData());

        expect($raced)->toBeTrue()
            ->and($acme->members()->whereKey($bob->id)->count())->toBe(1)
            ->and($sent->pluck('body')->all())->toContain('This invitation has already been accepted.')
            ->and($sent->pluck('title')->all())->not->toContain('Welcome to Acme!');
    });

    test('acceptInvite attaches nothing for an invite that is no longer valid', function () {
        $stale = OrganizationInvite::query()->find($this->invite->id);
        $this->invite->revoke();

        $accepted = app(InviteAcceptController::class)->acceptInvite($stale, $this->bob);

        expect($accepted)->toBeFalse()
            ->and($this->acme->hasMember($this->bob))->toBeFalse()
            ->and(sentFilamentNotificationData())->toBe([]);
    });
});

describe('the plain token never reaches the session (BUG-62)', function () {
    beforeEach(function () {
        $this->invite = OrganizationInvite::factory()->withToken($this->token = Str::random(64))->create(['email' => 'bob@example.com']);
    });

    test('the link is not recorded for', function (string $who) {
        $bob = fn () => User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'bob@example.com']);

        match ($who) {
            'guest with an account' => $bob(),
            'guest without an account' => null,
            'bob logged in' => $this->actingAs($bob()),
            'eve logged in' => $this->actingAs(User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'eve@example.com'])),
        };

        $this->get(route('invite.accept', $this->token));

        expect(json_encode(session()->all()))->not->toContain($this->token)
            ->not->toContain(hash('sha256', $this->token))
            ->and((string) session('_previous.url'))->not->toContain('/invite/accept/');
    })->with(['guest with an account', 'guest without an account', 'bob logged in', 'eve logged in']);

    test('other pages still record the previous URL', function () {
        $this->get(Filament::getLoginUrl());

        expect(session('_previous.url'))->toBe(Filament::getLoginUrl());
    });

    test('the framework session middleware resolves to the app one', function () {
        expect(app(FrameworkStartSession::class))->toBeInstanceOf(StartSession::class);
    });
});

describe('the refusal reaches the login page through the notification mailbox (REF-60)', function () {
    $document = ['Sec-Fetch-Dest' => 'document'];

    it('shows the message of a refused invitation link on the login page, once', function () use ($document) {
        $this->withHeaders($document)->get(route('invite.accept', Str::random(64)))->assertRedirect(Filament::getLoginUrl());

        $first = $this->withHeaders($document)->get(Filament::getLoginUrl())->assertOk();
        $second = $this->withHeaders($document)->get(Filament::getLoginUrl())->assertOk();

        expect($first->getContent())->toContain('This invitation link is invalid.')
            ->and($second->getContent())->not->toContain('This invitation link is invalid.');
    });

    it('keeps the notification mailbox scope of the session across the redirect and the login page', function () use ($document) {
        $this->withHeaders($document)->get(route('invite.accept', Str::random(64)))->assertRedirect(Filament::getLoginUrl());
        $scope = session('filament.notifications.mailbox');

        $this->withHeaders($document)->get(Filament::getLoginUrl())->assertOk();

        expect($scope)->toBeString()->not->toBe('')
            ->and(session('filament.notifications.mailbox'))->toBe($scope);
    });

    it('shows the message of a revoked invitation on the login page after the redirect', function () use ($document) {
        $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create(['email' => 'revoked@example.com']);
        $invite->revoke();

        $this->withHeaders($document)->get(route('invite.accept', $token))->assertRedirect(Filament::getLoginUrl());

        $this->withHeaders($document)->get(Filament::getLoginUrl())
            ->assertOk()
            ->assertSee('This invitation has been revoked. Please contact the organization admin for a new invite.');
    });
});
