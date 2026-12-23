<?php

/*
 * The sidebar's sections (config/ui.php `nav`, App\Support\Navigation\Sidebar).
 */

use App\Models\Warehouse;
use App\Reports\Reports;
use App\Support\Navigation\Sidebar;

it('links Reports to the reports page, not to each report', function () {
    $user = userWithPermissions(Warehouse::factory()->create(), ['stock.view', 'report.stock_card.view', 'report.damage.view']);

    $page = $this->actingAs($user)->get(route('stock'))->assertOk()
        ->assertSee('href="'.route('reports').'"', false);

    foreach (array_keys(Reports::all()) as $key) {
        $page->assertDontSee('href="'.route('reports.show', $key).'"', false);
    }
});

it('keeps Reports marked while a report is open', function () {
    $user = userWithPermissions(Warehouse::factory()->create(), ['stock.view', 'report.stock_card.view']);

    $html = $this->actingAs($user)->get(route('reports.show', 'stock-card'))->assertOk()->getContent();

    expect($html)->toMatch('/href="'.preg_quote(route('reports'), '/').'"[^>]*?aria-current="page"/s');
});

it('links Settings to the settings page, not to each tab', function () {
    $page = $this->actingAs(userWithRole('ADMIN'))->get(route('stock'))->assertOk()
        ->assertSee('href="'.route('settings').'"', false);

    foreach (config('ui.settings_tabs') as $tab) {
        // The tabs themselves are only on the Settings pages.
        $page->assertDontSee('href="'.route($tab['route']).'"', false);
    }
});

it('names the entries in Title Case in English, and leaves the page title and the other languages as written', function () {
    $labels = function (string $locale): array {
        app()->setLocale($locale);

        return array_column(array_merge(...array_column(Sidebar::for(userWithRole('ADMIN')), 'items')), 'label', 'key');
    };

    expect($labels('en'))
        ->toMatchArray(['home' => 'Home', 'draft-receipts' => 'Draft Receipts', 'delivery-note' => 'Delivery Notes', 'stock-by-expiry' => 'Stock by Expiry', 'opening-balance' => 'Opening Balances'])
        ->and(__('drafts.types.receipt.title'))->toBe('Draft receipts')
        ->and($labels('fr')['delivery-note'])->toBe('Bons de livraison')
        ->and($labels('ar')['delivery-note'])->toBe('أذونات التسليم');
});

it('titles every list card in every language', function (string $locale) {
    $titles = require lang_path($locale.'/lists.php');

    // The operation and draft lists look their title up by slug.
    $slugs = array_column([...config('transactions.types'), ...config('transactions.drafts')], 'slug');

    expect($slugs)->not->toBeEmpty()
        ->and(array_keys($titles))->toBe(array_keys(require lang_path('en/lists.php')))
        ->and(array_diff($slugs, array_keys($titles)))->toBe([]);
})->with(['en', 'ar', 'fr']);

it('leaves out sections the user can see nothing of', function () {
    $user = userWithPermissions(Warehouse::factory()->create(), ['stock.view']);

    $labels = array_column(Sidebar::for($user), 'label');

    expect($labels)->toContain(__('nav.sections.inventory'))
        ->not->toContain(__('nav.sections.setup'));
});

it('translates every section heading', function (string $locale) {
    foreach (config('ui.nav') as $section) {
        if ($section['label'] !== null) {
            expect(__($section['label'], [], $locale))->not->toBe($section['label']);
        }
    }
})->with(['en', 'ar', 'fr']);
