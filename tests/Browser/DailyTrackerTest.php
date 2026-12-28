<?php

namespace Tests\Browser;

use App\Models\User;
use App\Models\Warehouse;
use App\Services\Pallets\PalletLedgerService;
use App\Support\CompanyTime;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletScope;
use Facebook\WebDriver\WebDriverBy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;
use Tests\Support\Stock;

/**
 * The daily tracker in a real browser: a receipt entered from start to finish
 * at each size, and no page scrolling sideways in English / light and Arabic /
 * dark. DUSK_SCREENSHOTS=1 keeps a picture of every page (screenshots/tracker).
 */
class DailyTrackerTest extends DuskTestCase
{
    private static ?User $user = null;

    private static ?PalletScope $scope = null;

    /** @var list<string> receipt ids, one per size */
    private static array $receipts = [];

    private static string $movement = '';

    protected function setUp(): void
    {
        parent::setUp();

        // One set of data for the whole class, committed so the app under test sees it.
        if (self::$user === null) {
            Artisan::call('migrate:fresh', ['--drop-types' => true]);
            Cache::store('file')->flush();

            $stock = Stock::create();
            $stock->user->warehouses()->attach(Warehouse::factory()->create(['code' => 'TRP', 'name' => 'Tripoli']));
            self::$user = $stock->user;
            self::$scope = new PalletScope($stock->warehouse->id, $stock->customer->id, 'FROZEN');

            foreach (range(1, 4) as $i) {
                self::$receipts[] = $stock->post('IN', [$stock->line('BEANS', 24)])->id;
            }

            self::$movement = app(PalletLedgerService::class)->setOpening(self::$scope, CompanyTime::today()->startOfMonth()->subMonths(2), '40', self::$user)->id;
        }

        self::$user->update(['preferred_lang' => 'en', 'preferred_theme' => 'light']);
    }

    public function test_a_receipt_is_entered_at_every_size(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->loginAs(self::$user->id);

            foreach (array_keys(self::SIZES) as $i => $size) {
                $receipt = self::$receipts[$i];
                $this->viewport($browser, $size)->visit('/daily-tracker/new')->waitFor('#field-customerId', 10)
                    ->select('#field-customerId', self::$scope->customerId)
                    ->pause(500)
                    ->select('#field-storageStatus', 'FROZEN')
                    ->waitFor("input[name=document][value=\"$receipt\"]", 10);
                // Clear of the sticky footer, as a person would scroll.
                $browser->script("document.querySelector('input[name=document][value=\"$receipt\"]').scrollIntoView({ block: 'center' })");
                $browser->driver->findElement(WebDriverBy::cssSelector("input[name=document][value=\"$receipt\"]"))->click();
                // Wrapping opens as soon as pallets or boxes are typed, before the server answers.
                $browser->waitUntil("document.querySelector('input[name=document]:checked') !== null")
                    ->assertDisabled('#field-palletsWrapped')
                    ->type('#field-looseBoxes', '2')
                    ->assertEnabled('#field-palletsWrapped')
                    ->clear('#field-looseBoxes')->keys('#field-looseBoxes', ' ', '{backspace}')
                    ->waitUntilDisabled('#field-palletsWrapped', 10)
                    ->type('#field-pallets', '5')
                    ->assertEnabled('#field-palletsWrapped')
                    ->type('#field-palletsWrapped', '5')
                    ->waitUntilEnabled('[data-form-footer] button[type=submit]', 10)
                    ->waitForTextIn('[data-balance-closing]', (string) (45 + $i * 5), 10);
                $this->picture($browser, "form-filled-$size");
                $browser->click('[data-form-footer] button[type=submit]')
                    ->waitUntil('/daily-tracker\/\d+$/.test(location.pathname)', 10)
                    ->waitForText('Receipt', 10);
                $this->picture($browser, "saved-$size");
            }
        });

        $this->assertSame(55, PalletLedger::balanceOn(self::$scope, CompanyTime::today()));
    }

    public function test_no_page_scrolls_sideways(): void
    {
        $pages = ['list' => '/daily-tracker', 'new' => '/daily-tracker/new', 'openings' => '/daily-tracker/opening', 'opening' => '/daily-tracker/opening/new', 'adjustment' => '/daily-tracker/adjustment', 'month-close' => '/daily-tracker/month-close', 'sheet' => '/reports/daily-tracker', 'monthly' => '/reports/tracker-monthly', 'transfers' => '/reports/tracker-transfers', 'show' => '/daily-tracker/'.self::$movement];
        $problems = [];

        $this->browse(function (Browser $browser) use ($pages, &$problems) {
            $browser->loginAs(self::$user->id);

            foreach ([['en', 'light'], ['ar', 'dark']] as [$language, $theme]) {
                self::$user->update(['preferred_lang' => $language, 'preferred_theme' => $theme]);

                foreach (array_keys(self::SIZES) as $size) {
                    foreach ($pages as $name => $path) {
                        $this->viewport($browser, $size)->visit($path)->waitFor('main', 10)
                            ->pause(350)->waitUntilMissing('[aria-busy="true"]', 10);

                        if ($name === 'sheet') {
                            // The filters are behind a button on a phone.
                            $size === 'phone' && $browser->click('[data-filters-button]')->waitFor('#report-filter-customer', 10);

                            if ($browser->value('#report-filter-storage') !== 'FROZEN') {
                                $browser->select('#report-filter-customer', self::$scope->customerId)->pause(700)->select('#report-filter-storage', 'FROZEN');
                            }

                            $size === 'phone' && $browser->pause(700)->click('[data-filters-apply]');
                            $browser->waitFor('table[data-list] tbody tr', 10)->pause(700);
                        }

                        if ($name === 'adjustment') {
                            $browser->select('#field-customerId', self::$scope->customerId)->pause(500)
                                ->select('#field-storageStatus', 'FROZEN')->pause(500)->type('#field-counted', '35')
                                ->waitForTextIn('[data-difference]', '-', 10);
                        }

                        if ($name === 'new') {
                            $browser->select('#field-customerId', self::$scope->customerId)->pause(500)
                                ->select('#field-storageStatus', 'FROZEN')->waitFor('[data-balance-closing]', 10);
                        }

                        $over = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth')[0];

                        if ($over > 1) {
                            $problems[] = "$name $size $language: +{$over}px";
                        }

                        $this->picture($browser, "$name-$size-$language");
                    }
                }
            }
        });

        $this->assertSame([], $problems);
    }

    private function picture(Browser $browser, string $name): void
    {
        if (getenv('DUSK_SCREENSHOTS')) {
            $browser->screenshot('tracker/'.$name);
        }
    }
}
