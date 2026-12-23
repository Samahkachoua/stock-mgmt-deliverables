<?php

use App\Livewire\Drafts\DraftList;
use App\Livewire\Items\ItemList;
use App\Livewire\Notifications\NotificationList;
use App\Livewire\Settings\Announcements;
use App\Livewire\Settings\Branches;
use App\Livewire\Settings\Customers;
use App\Livewire\Settings\Users;
use App\Livewire\Settings\Warehouses;
use App\Livewire\Transactions\TransactionList;
use App\Livewire\Trips\TripList;
use App\Models\Announcement;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Stock;

// Status tabs above a list's table (x-status-tabs, App\Support\Lists\StatusTabs).

beforeEach(function () {
    $this->stock = Stock::create();
    $this->manager = userWithRole('MANAGER', $this->stock->warehouse);
    $this->stock->post('IN', [$this->stock->line('BEANS', 3, 'BOX')]);
});

/**
 * @return array<string, int|null> tab key ('' = All) => count
 */
function tabCounts(mixed $list): array
{
    return array_column($list->viewData('tabs'), 'count', 'key');
}

it('replaces the status filter with tabs counting what the other filters match', function () {
    DB::table('approval_threshold')->insert(['scope' => 'GLOBAL', 'transaction_type' => 'DAMAGE', 'qty_base' => 10]);
    $pending = $this->stock->post('DAMAGE', [$this->stock->line('BEANS', 12)], userWithRole('OPERATOR', $this->stock->warehouse), reason: 'HANDLING');
    $posted = $this->stock->post('DAMAGE', [$this->stock->line('BEANS', 1)], $this->manager, reason: 'HANDLING');
    $pending->refresh();
    $posted->refresh();

    $list = Livewire::actingAs($this->manager)->test(TransactionList::class, ['type' => 'DAMAGE'])
        ->assertSee(__('lists.tabs.label'))
        ->assertDontSee(__('transactions.filters.all_statuses'));

    // All first, then Pending approval · Completed · Rejected · Cancelled.
    $expected = ['' => 2, 'PENDING_APPROVAL' => 0, 'POSTED' => 0, 'REJECTED' => 0, 'CANCELLED' => 0];
    $expected[$pending->status]++;
    $expected[$posted->status]++;
    expect(array_keys(tabCounts($list)))->toBe(['', 'PENDING_APPROVAL', 'POSTED', 'REJECTED', 'CANCELLED'])
        ->and(tabCounts($list))->toBe($expected);

    // A tab shows only its records.
    $list->set('status', $posted->status)->assertSee($posted->doc_no)->assertDontSee($pending->doc_no);

    // Search narrows every tab's count, and the tab stays.
    $list->set('search', $pending->doc_no);
    expect(tabCounts($list)[''])->toBe(1)
        ->and(tabCounts($list)[$pending->status])->toBe(1)
        ->and($list->get('status'))->toBe($posted->status);
});

it('goes back to page 1 when the tab changes and keeps the tab in the session', function () {
    // One more than a page (TransactionList::PER_PAGE).
    foreach (range(1, TransactionList::PER_PAGE + 1) as $i) {
        $this->stock->post('DAMAGE', [$this->stock->line('BEANS', 1)], $this->manager, reason: 'HANDLING');
    }

    $list = Livewire::actingAs($this->manager)->test(TransactionList::class, ['type' => 'DAMAGE'])
        ->call('setPage', 2);
    expect($list->get('paginators')['page'] ?? 1)->toBe(2);

    $list->set('status', 'POSTED');
    expect($list->get('paginators')['page'] ?? 1)->toBe(1);

    // Coming back to the list opens the same tab.
    expect(Livewire::actingAs($this->manager)->test(TransactionList::class, ['type' => 'DAMAGE'])->get('status'))->toBe('POSTED');
});

it('shows tabs on lists with two statuses too', function (string $type) {
    $list = Livewire::actingAs($this->manager)->test(TransactionList::class, ['type' => $type])
        ->assertSee(__('lists.tabs.label'))
        ->assertDontSee(__('transactions.filters.all_statuses'));

    expect(array_keys(tabCounts($list)))->toBe(['', 'POSTED', 'CANCELLED']);
})->with(['IN', 'OPENING_BALANCE']);

it('counts items per Active / Inactive tab', function () {
    $total = Product::query()->count();
    Product::query()->whereKey($this->stock->id('BEANS'))->update(['active' => false]);

    $list = Livewire::actingAs(userWithRole('ADMIN', $this->stock->warehouse))->test(ItemList::class)
        ->assertSee(__('lists.tabs.label'));

    expect(tabCounts($list))->toBe(['' => $total, 'active' => $total - 1, 'inactive' => 1]);

    $list->set('status', 'inactive');
    expect($list->viewData('items')->total())->toBe(1);
});

it('counts trips per payment tab', function () {
    $list = Livewire::actingAs(userWithRole('ADMIN', $this->stock->warehouse))->test(TripList::class)
        ->assertSee(__('lists.tabs.label'))
        ->assertDontSee(__('trips.filters.all_payments'));

    expect(tabCounts($list))->toBe(['' => 0, 'NOT_PAID' => 0, 'PAID' => 0]);
});

it('shows tabs on both draft lists and on notifications', function (string $type) {
    $list = Livewire::actingAs($this->manager)->test(DraftList::class, ['type' => $type])
        ->assertSee(__('lists.tabs.label'))
        ->assertDontSee(__('transactions.filters.all_statuses'));

    expect(tabCounts($list))->toBe(['' => 0, 'DRAFT' => 0, 'POSTED' => 0, 'CANCELLED' => 0]);
})->with(['IN', 'OUT']);

it('counts notifications per read state', function () {
    $now = now();
    foreach ([[null, null], [$now, null], [$now, $now]] as [$read, $resolved]) {
        DB::table('notification')->insert([
            'user_id' => $this->manager->id, 'kind' => 'INFO', 'event' => 'draft.updated', 'entity' => 'stock_draft', 'entity_id' => 1, 'params' => '{}',
            'read_at' => $read, 'resolved_at' => $resolved, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $list = Livewire::actingAs($this->manager)->test(NotificationList::class)
        ->assertSee(__('lists.tabs.label'));

    expect(tabCounts($list))->toBe(['' => 3, 'unread' => 1, 'read' => 1, 'closed' => 1]);
});

it('shows Active / Inactive tabs on the settings lists', function () {
    $admin = userWithRole('ADMIN', $this->stock->warehouse);
    Customer::factory()->create(['active' => false]);
    $customers = Customer::query()->count();

    $list = Livewire::actingAs($admin)->test(Customers::class)->call('loadRows')
        ->assertSee(__('lists.tabs.label'));
    expect(tabCounts($list))->toBe(['' => $customers, 'active' => $customers - 1, 'inactive' => 1]);

    $list->set('status', 'inactive');
    expect($list->viewData('rows')->total())->toBe(1);

    User::factory()->create(['active' => false]);
    $users = Livewire::actingAs($admin)->test(Users::class)->set('status', 'inactive');
    expect(tabCounts($users)['inactive'])->toBe(1)
        ->and($users->instance()->users()->total())->toBe(1);

    foreach ([Warehouses::class, Branches::class] as $page) {
        expect(array_keys(tabCounts(Livewire::actingAs($admin)->test($page))))->toBe(['', 'active', 'inactive']);
    }
});

it('shows Scheduled / Active / Ended tabs on announcements', function () {
    $admin = userWithRole('ADMIN', $this->stock->warehouse);
    foreach ([[1, 2], [-1, 1], [-2, -1]] as [$start, $end]) {
        Announcement::create([
            'title_en' => 'Notice', 'body_en' => 'Body', 'style' => 'info', 'audience' => 'all',
            'starts_at' => now()->addDays($start), 'ends_at' => now()->addDays($end), 'created_by' => $admin->id,
        ]);
    }

    $list = Livewire::actingAs($admin)->test(Announcements::class)->call('loadRows');

    expect(tabCounts($list))->toBe(['' => 3, 'scheduled' => 1, 'active' => 1, 'ended' => 1]);
});
