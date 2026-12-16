<?php

use App\Livewire\AnnouncementBanner;
use App\Livewire\Settings\Announcements;
use App\Models\Announcement;
use App\Models\Customer;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\CompanyTime;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function announcement(array $attributes = []): Announcement
{
    return Announcement::create($attributes + [
        'title_en' => 'Warehouse closed on 25 Dec',
        'body_en' => 'Orders for that day go out on 26 Dec.',
        'style' => 'info',
        'audience' => 'all',
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'created_by' => User::factory()->create()->id,
    ]);
}

it('adds an announcement in company time and records it', function () {
    $admin = userWithRole('ADMIN');
    $zone = CompanyTime::zone();

    Livewire::actingAs($admin)
        ->test(Announcements::class)
        ->call('add')
        ->set('form.title_en', ' Closed on 25 Dec ')
        ->set('form.body_en', "Line one\nLine two")
        ->set('form.title_ar', 'مغلق في 25 كانون الأول')
        ->set('form.style', 'important')
        ->set('form.audience', 'staff')
        ->set('form.starts_at', '2026-12-20T08:00')
        ->set('form.ends_at', '2026-12-26T18:00')
        ->call('save')
        ->assertHasNoErrors();

    $announcement = Announcement::firstOrFail();

    expect($announcement->title_en)->toBe('Closed on 25 Dec')
        ->and($announcement->style)->toBe('important')
        ->and($announcement->audience)->toBe('staff')
        ->and($announcement->created_by)->toBe((string) $admin->id)
        ->and($announcement->starts_at->setTimezone($zone)->format('Y-m-d H:i'))->toBe('2026-12-20 08:00')
        ->and(DB::table('audit_log')->where('entity', 'announcement')->where('entity_id', $announcement->id)->value('action'))->toBe('CREATE');
});

it('requires English, an end after the start, and drops a customer unless for customer users', function () {
    $customer = Customer::factory()->create();

    Livewire::actingAs(userWithRole('ADMIN'))
        ->test(Announcements::class)
        ->call('add')
        ->set('form.starts_at', '2026-12-20T08:00')
        ->set('form.ends_at', '2026-12-20T08:00')
        ->call('save')
        ->assertHasErrors(['form.title_en' => 'required', 'form.body_en' => 'required', 'form.ends_at' => 'after'])
        ->set('form.title_en', 'Hello')
        ->set('form.body_en', 'World')
        ->set('form.ends_at', '2026-12-21T08:00')
        ->set('form.audience', 'all')
        ->set('form.customer_id', (string) $customer->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Announcement::firstOrFail()->customer_id)->toBeNull();
});

it('edits and deletes an announcement', function () {
    $announcement = announcement();

    Livewire::actingAs(userWithRole('ADMIN'))
        ->test(Announcements::class)
        ->call('edit', $announcement->id)
        ->assertSet('form.title_en', 'Warehouse closed on 25 Dec')
        ->set('form.title_en', 'Changed')
        ->call('save')
        ->assertHasNoErrors()
        ->call('askDelete', $announcement->id)
        ->assertSet('confirm.action', 'delete')
        ->call('runConfirmed');

    expect(Announcement::find($announcement->id))->toBeNull()
        ->and(DB::table('audit_log')->where('entity', 'announcement')->where('entity_id', $announcement->id)->pluck('action')->all())
        ->toContain('UPDATE', 'DELETE');
});

it('keeps the page to users with the permission', function () {
    $this->actingAs(userWithRole('OPERATOR'))->get(route('settings.announcements'))->assertForbidden();
    $this->actingAs(userWithRole('ADMIN'))->get(route('settings.announcements'))->assertOk();

    $viewer = userWithPermissions(Warehouse::factory()->create(), ['announcement.view']);

    Livewire::actingAs($viewer)->test(Announcements::class)->call('add')->assertForbidden();
});

it('shows only announcements inside their time window', function () {
    $now = announcement(['title_en' => 'Now on']);
    announcement(['title_en' => 'Not yet', 'starts_at' => now()->addHour(), 'ends_at' => now()->addDay()]);
    announcement(['title_en' => 'Already over', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subMinute()]);

    expect(AnnouncementBanner::forUser(userWithRole('OPERATOR'))->pluck('id')->all())->toBe([$now->id]);
});

it('shows each audience only to its users', function () {
    $acme = Customer::factory()->create();
    $other = Customer::factory()->create();

    $all = announcement(['audience' => 'all']);
    $staff = announcement(['audience' => 'staff']);
    $customers = announcement(['audience' => 'customers']);
    $acmeOnly = announcement(['audience' => 'customers', 'customer_id' => $acme->id]);
    announcement(['audience' => 'customers', 'customer_id' => $other->id]);

    $operator = userWithRole('OPERATOR');
    $portal = User::factory()->create(['customer_id' => $acme->id]);

    expect(AnnouncementBanner::forUser($operator)->pluck('id')->sort()->values()->all())->toBe(collect([$all->id, $staff->id])->sort()->values()->all())
        ->and(AnnouncementBanner::forUser($portal)->pluck('id')->sort()->values()->all())->toBe(collect([$all->id, $customers->id, $acmeOnly->id])->sort()->values()->all());
});

it('shows the text in the user’s language, English when it is empty', function () {
    $announcement = announcement(['title_ar' => 'مغلق', 'title_fr' => '']);

    app()->setLocale('ar');
    expect($announcement->title())->toBe('مغلق')->and($announcement->body())->toBe('Orders for that day go out on 26 Dec.');

    app()->setLocale('fr');
    expect($announcement->title())->toBe('Warehouse closed on 25 Dec');
});

it('hides a closed announcement for the session and shows it again at the next sign-in', function () {
    $announcement = announcement(['body_en' => "First line\nSecond <b>line</b>"]);
    $user = userWithRole('OPERATOR');

    $this->actingAs($user)->get(route('home'))
        ->assertSee('Warehouse closed on 25 Dec')
        ->assertSee('First line<br />', false)
        ->assertSee('&lt;b&gt;line&lt;/b&gt;', false);

    Livewire::actingAs($user)->test(AnnouncementBanner::class)
        ->assertSee('Warehouse closed on 25 Dec')
        ->call('dismiss', (string) $announcement->id)
        ->assertDontSee('Warehouse closed on 25 Dec');

    $this->get(route('home'))->assertDontSee('Warehouse closed on 25 Dec');

    event(new Login('web', $user, false));

    $this->get(route('home'))->assertSee('Warehouse closed on 25 Dec');
});
