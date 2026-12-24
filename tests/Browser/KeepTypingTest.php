<?php

namespace Tests\Browser;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;
use Tests\Support\Stock;

/**
 * A digit typed while the server is still answering is kept
 * (resources/js/keep-typing.js). Livewire replaces the whole `lines` property
 * when the server changes any part of it (here: the next blank row appended
 * once a quantity is filled), which used to turn "50" back into "5".
 */
class KeepTypingTest extends DuskTestCase
{
    private static bool $seeded = false;

    private static string $userId = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$seeded) {
            Artisan::call('migrate:fresh', ['--drop-types' => true]);
            Cache::store('file')->flush();

            self::$userId = Stock::create()->user->id;
            self::$seeded = true;
        }

        User::whereKey(self::$userId)->update(['preferred_lang' => 'en', 'preferred_theme' => 'light']);
    }

    public function test_a_digit_typed_during_a_slow_answer_is_kept(): void
    {
        $customer = Customer::where('code', 'ACME')->value('id');
        $qty = '[data-line] input[inputmode="numeric"]';

        $this->browse(function (Browser $browser) use ($customer, $qty) {
            $browser->loginAs(self::$userId)
                ->resize(1440, 900)
                ->visit('/receive/new')
                ->select('#field-customer', (string) $customer)
                ->waitUntilEnabled('[data-line] input[role="combobox"]')
                ->click('[data-line] input[role="combobox"]')
                ->type('[data-line] input[role="combobox"]', 'beans')
                ->waitFor('[data-line] [role="option"]')
                ->pause(500)
                ->click('[data-line] [role="option"]')
                ->waitUntilEnabled($qty)
                ->pause(500);

            // From now on every answer takes 1.5 s, as on a slow connection.
            $browser->script(<<<'JS'
                const fetch = window.fetch;
                window.__pending = 0;
                window.fetch = (...args) => {
                    window.__pending++;
                    return fetch(...args)
                        .then((response) => new Promise((resolve) => setTimeout(() => resolve(response), 1500)))
                        .finally(() => window.__pending--);
                };
            JS);

            // "5", a pause long enough for the update to go out, then "0" while it is on its way.
            $browser->click($qty)->keys($qty, '5')
                ->waitUsing(5, 50, fn () => $browser->script('return window.__pending > 0')[0])
                ->keys($qty, '0')
                ->pause(300)
                ->waitUsing(10, 100, fn () => $browser->script('return window.__pending === 0')[0])
                ->pause(800)
                ->waitUsing(10, 100, fn () => $browser->script('return window.__pending === 0')[0]);

            $browser->assertInputValue($qty, '50');

            $server = $browser->script(<<<'JS'
                const wire = window.Livewire.find(document.querySelector('[data-line]').closest('[wire\\:id]').getAttribute('wire:id'));
                return Object.values(wire.__instance.canonical.lines)[0].qty;
            JS)[0];
            $this->assertSame('50', (string) $server);
        });
    }
}
