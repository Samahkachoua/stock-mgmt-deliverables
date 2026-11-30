<?php

use App\Livewire\Drafts\DraftForm;
use Livewire\Livewire;
use Tests\Support\Stock;

/*
 * A record page (details of an operation or a draft, editing a draft) has
 * "New <type>" in its breadcrumb, right after the list, for whoever may
 * create one: Home › Draft receipts › New Draft Receipt › DRR-ACME-2026-000001.
 */

beforeEach(function () {
    $this->stock = Stock::create();
});

/**
 * The breadcrumb's text, crumb by crumb ("Home › Receipts › …").
 *
 * @return list<string>
 */
function crumbsOf(string $html): array
{
    preg_match('/<nav[^>]*data-breadcrumbs[^>]*>(.*?)<\/nav>/s', $html, $nav);
    preg_match_all('/<li[^>]*>(.*?)<\/li>/s', $nav[1] ?? '', $items);

    return array_map(fn (string $item) => html_entity_decode(trim(strip_tags($item))), $items[1]);
}

it('puts New <type> between the list and the operation on its details page', function () {
    $receipt = $this->stock->post('IN', [$this->stock->line('BEANS', 5)]);
    $damage = $this->stock->post('DAMAGE', [$this->stock->line('BEANS', 1)], reason: 'TRANSPORT');

    $page = $this->actingAs($this->stock->user)->get(route('receive.show', $receipt->doc_no))->assertOk();

    expect(crumbsOf($page->getContent()))->toBe([
        __('nav.home'), __('transactions.types.receive.title'), __('transactions.types.receive.new'), $receipt->doc_no,
    ]);
    $page->assertSee(route('receive.create'), false);

    $page = $this->get(route('damage.show', $damage->doc_no))->assertOk()->assertSee(route('damage.create'), false);
    expect(crumbsOf($page->getContent())[2])->toBe(__('transactions.types.damage.new'));
});

it('has no New delivery note crumb: they are only made from orders', function () {
    $this->stock->post('IN', [$this->stock->line('BEANS', 5)]);
    $note = $this->stock->post('OUT', [$this->stock->line('BEANS', 1)]);

    $page = $this->actingAs($this->stock->user)->get(route('delivery-note.show', $note->doc_no))->assertOk();

    expect(crumbsOf($page->getContent()))->toBe([__('nav.home'), __('transactions.types.delivery_note.title'), $note->doc_no]);
});

it('puts New <draft> on the draft details and edit pages, not on the new page', function () {
    $this->stock->post('IN', [$this->stock->line('BEANS', 5)]);
    $order = $this->stock->order([$this->stock->line('BEANS', 1)]);

    $page = $this->actingAs($this->stock->user)->get(route('orders.show', $order->doc_no))->assertOk()
        ->assertSee(route('orders.create'), false);
    expect(crumbsOf($page->getContent()))->toBe([
        __('nav.home'), __('drafts.types.order.title'), __('drafts.types.order.new'), $order->doc_no,
    ]);

    $edit = Livewire::actingAs($this->stock->user)->test(DraftForm::class, ['type' => 'OUT', 'reference' => $order->doc_no]);
    expect(crumbsOf($edit->html()))->toBe([
        __('nav.home'), __('drafts.types.order.title'), __('drafts.types.order.new'), $order->doc_no, __('drafts.actions.edit'),
    ]);

    $new = Livewire::actingAs($this->stock->user)->test(DraftForm::class, ['type' => 'OUT']);
    expect(crumbsOf($new->html()))->toBe([__('nav.home'), __('drafts.types.order.title'), __('drafts.types.order.new')]);
});

it('shows the crumb only to users who may create that type', function () {
    $receipt = $this->stock->post('IN', [$this->stock->line('BEANS', 5)]);
    $viewer = userWithPermissions($this->stock->warehouse, ['stock.in.view']);

    $page = $this->actingAs($viewer)->get(route('receive.show', $receipt->doc_no))->assertOk();

    expect(crumbsOf($page->getContent()))->not->toContain(__('transactions.types.receive.new'));
});
