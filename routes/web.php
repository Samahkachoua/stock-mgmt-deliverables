<?php

use App\Http\Controllers\DraftController;
use App\Http\Controllers\ImportFileController;
use App\Http\Controllers\ItemStockController;
use App\Http\Controllers\ListPresetController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\LogoutController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PasswordResetLinkController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TripController;
use App\Livewire\Account\ChangePassword;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\ResetPassword;
use App\Livewire\Dashboard;
use App\Livewire\Drafts\DraftForm;
use App\Livewire\Drafts\DraftList;
use App\Livewire\Drafts\DraftPage;
use App\Livewire\Home;
use App\Livewire\Imports\ImportJobPage;
use App\Livewire\Imports\ImportList;
use App\Livewire\Imports\ImportUpload;
use App\Livewire\Items\ItemForm;
use App\Livewire\Items\ItemList;
use App\Livewire\Notifications\NotificationList;
use App\Livewire\Pallets\AdjustmentForm;
use App\Livewire\Pallets\MonthClose;
use App\Livewire\Pallets\MovementForm;
use App\Livewire\Pallets\MovementList;
use App\Livewire\Pallets\MovementPage;
use App\Livewire\Pallets\OpeningForm;
use App\Livewire\Pallets\OpeningList;
use App\Livewire\Reports\ReportPage;
use App\Livewire\Settings;
use App\Livewire\Stock\StockByExpiryPage;
use App\Livewire\Stock\StockPage;
use App\Livewire\Transactions\TransactionForm;
use App\Livewire\Transactions\TransactionList;
use App\Livewire\Trips\TripForm;
use App\Livewire\Trips\TripList;
use App\Livewire\Trips\TripPage;
use App\Support\Navigation\Sidebar;
use App\Support\Transactions\Documents;
use Illuminate\Support\Facades\Route;

// No self-registration: accounts are created by an administrator.
Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');

    // "Forgot password?": an emailed link (App\Support\Auth\PasswordReset). The link's
    // token moves into the session at once, so the form's URL carries no token.
    Route::get('/forgot-password', ForgotPassword::class)->name('password.request');
    Route::get('/reset-password/{token}', PasswordResetLinkController::class)
        ->name('password.reset')
        ->middleware('throttle:20,15');
    Route::get('/reset-password', ResetPassword::class)->name('password.reset.form');
});

Route::post('/locale/{locale}', LocaleController::class)->name('locale.update');

Route::post('/logout', LogoutController::class)->middleware('auth')->name('logout');

Route::middleware(['auth', 'password.changed', 'warehouse'])->group(function () {
    // Home: what needs the user now, quick starts and a few figures; one page for
    // staff and another for customer users (App\Livewire\Home).
    Route::get('/', Home::class)->name('home');

    // Owner dashboard: figures, charts and short tables (dashboard.view, ADMIN for now).
    // Account menu › Change password: every signed-in user, for their own account.
    Route::get('/account/password', ChangePassword::class)->name('account.password');

    // Notifications (the top bar's bell): every signed-in user, their own only.
    Route::get('/notifications', NotificationList::class)->name('notifications');
    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])
        ->name('notifications.open')
        ->whereNumber('notification');

    Route::get('/dashboard', Dashboard::class)->name('dashboard')->middleware('can:dashboard.view');

    // Each settings tab is its own page; permissions come from config('ui.settings_tabs').
    Route::get('/settings', SettingsController::class)->name('settings')->middleware('can:settings.open');

    $settingsPages = [
        'settings.warehouses' => Settings\Warehouses::class,
        'settings.customers' => Settings\Customers::class,
        'settings.branches' => Settings\Branches::class,
        'settings.storage-emails' => Settings\StorageEmails::class,
        'settings.units' => Settings\Units::class,
        'settings.drivers' => Settings\Drivers::class,
        'settings.approval-limits' => Settings\ApprovalLimits::class,
        'settings.users' => Settings\Users::class,
        'settings.roles' => Settings\Roles::class,
        'settings.announcements' => Settings\Announcements::class,
        'settings.general' => Settings\General::class,
    ];

    foreach (config('ui.settings_tabs') as $tab) {
        Route::get('/settings/'.str($tab['route'])->after('settings.'), $settingsPages[$tab['route']])
            ->name($tab['route'])
            ->middleware('can:'.$tab['permission']);
    }

    // Transfer lines that arrived short, for managers: now a report with exports.
    Route::redirect('/transfer/shortages', '/reports/transfer-shortages')->name('transfer.shortages');

    // Stock (stock.view) and one item's stock in one warehouse (stock.item.view).
    Route::get('/stock', StockPage::class)->name('stock')->middleware('can:stock.view');
    Route::get('/stock/{product}/{warehouse}', [ItemStockController::class, 'show'])
        ->name('stock.item')
        ->whereNumber(['product', 'warehouse'])
        ->middleware('can:stock.item.view');
    // The Stock page per lot (batch + expiry date); its own report permission.
    Route::get('/stock-by-expiry', StockByExpiryPage::class)->name('stock-by-expiry')->middleware('can:report.stock_by_expiry.view');
    // From the top bar search: the Stock page filtered to an item or a customer.
    Route::get('/stock/for-item/{product}', [ListPresetController::class, 'stockItem'])
        ->name('stock.for-item')
        ->whereNumber('product')
        ->middleware('can:stock.view');
    Route::get('/stock/for-customer/{customer}', [ListPresetController::class, 'stockCustomer'])
        ->name('stock.for-customer')
        ->whereNumber('customer')
        ->middleware('can:stock.view');

    // Reports (the add-report skill). Each report checks its own permission
    // (Report::permission(): report.<key>.view; the audit log audit.view). Filters live in the session,
    // never in the URL; Excel/PDF come from the page's export() action.
    Route::get('/reports', [ReportController::class, 'index'])->name('reports')->middleware('can:reports.open');
    Route::get('/reports/{report}', ReportPage::class)->name('reports.show')->where('report', '[a-z-]+');
    // A month of the daily tracker: sets the Daily sheet's filters, then opens it.
    Route::get('/reports/daily-tracker/month/{movement}/{month}', [ListPresetController::class, 'dailyTracker'])
        ->name('reports.daily-tracker.month')
        ->whereNumber('movement')
        ->where('month', '\d{4}-\d{2}');

    // An item's stock card: sets the report's filters, then opens /reports/stock-card.
    Route::get('/reports/stock-card/item/{product}/{warehouse}', [ListPresetController::class, 'stockCard'])
        ->name('reports.stock-card.item')
        ->whereNumber(['product', 'warehouse']);

    // Every transaction type gets the same three pages: list, new, details.
    // Built from config only, so registering routes never needs the database.
    foreach (config('transactions.types') as $code => $type) {
        $slug = $type['slug'];
        // The type's view permission, or creating / approving it (AppServiceProvider).
        $view = 'can:documents.'.$slug;

        Route::get('/'.$slug, TransactionList::class)
            ->name($slug)
            ->defaults('type', $code)
            ->middleware($view);

        // Opens the list showing what is on its way here (dispatch/receive types only).
        Route::get('/'.$slug.'/incoming', [ListPresetController::class, 'incoming'])
            ->name($slug.'.incoming')
            ->defaults('type', $code)
            ->middleware($view);

        // No "New" page for a type created only from a draft (Delivery note, from an Order).
        if ($type['new'] ?? true) {
            Route::get('/'.$slug.'/new', TransactionForm::class)
                ->name($slug.'.create')
                ->defaults('type', $code)
                ->middleware('can:'.$type['create']);
        }

        Route::get('/'.$slug.'/{reference}', [TransactionController::class, 'show'])
            ->name($slug.'.show')
            ->defaults('type', $code)
            ->where('reference', Documents::REFERENCE)
            ->middleware($view);

        // A Confirmed Delivery note changed through its Order's form (`edit`: stock.out.edit;
        // the form checks the note's status and warehouse, StockTransactionPolicy::editConfirmed()).
        if (isset($type['edit'])) {
            Route::get('/'.$slug.'/{note}/edit', DraftForm::class)
                ->name($slug.'.edit')
                ->defaults('type', $code)
                ->where('note', Documents::REFERENCE)
                ->middleware('can:'.$type['edit']);
        }

        // A4 print view of the details page (CLAUDE.md "Printing").
        Route::get('/'.$slug.'/{reference}/print', [TransactionController::class, 'print'])
            ->name($slug.'.print')
            ->defaults('type', $code)
            ->where('reference', Documents::REFERENCE)
            ->middleware($view);
    }

    // Draft receipts / orders: list, new, details, edit, print. They never touch
    // stock until confirmed (on the details page, or "Save and confirm" on edit).
    foreach (config('transactions.drafts') as $code => $draft) {
        $slug = $draft['slug'];
        $open = 'can:drafts.'.strtolower($code).'.open';
        $reference = Documents::REFERENCE;

        Route::get('/'.$slug, DraftList::class)->name($slug)->defaults('type', $code)->middleware($open);
        Route::get('/'.$slug.'/new', DraftForm::class)->name($slug.'.create')->defaults('type', $code)->middleware('can:'.$draft['create']);
        Route::get('/'.$slug.'/{reference}', DraftPage::class)->name($slug.'.show')->defaults('type', $code)->where('reference', $reference)->middleware($open);
        Route::get('/'.$slug.'/{reference}/edit', DraftForm::class)->name($slug.'.edit')->defaults('type', $code)->where('reference', $reference)->middleware($open);
        Route::get('/'.$slug.'/{reference}/print', [DraftController::class, 'print'])->name($slug.'.print')->defaults('type', $code)->where('reference', $reference)->middleware($open);
    }

    // Trips (Outbound › Trips): a truck run carrying Delivery notes; list, new, details, edit, print.
    Route::middleware('can:trip.view')->group(function () {
        $reference = Documents::REFERENCE;

        Route::get('/trips', TripList::class)->name('trips');
        Route::get('/trips/new', TripForm::class)->name('trips.create')->middleware('can:trip.create');
        Route::get('/trips/{reference}', TripPage::class)->name('trips.show')->where('reference', $reference);
        Route::get('/trips/{reference}/edit', TripForm::class)->name('trips.edit')->where('reference', $reference)->middleware('can:trip.edit');
        Route::get('/trips/{reference}/print', [TripController::class, 'print'])->name('trips.print')->where('reference', $reference);
    });

    // Daily tracker: pallets in and out per warehouse, customer and storage status.
    Route::middleware('can:pallet.view')->group(function () {
        Route::get('/daily-tracker', MovementList::class)->name('daily-tracker');
        Route::get('/daily-tracker/new', MovementForm::class)->name('daily-tracker.create')->middleware('can:pallet.create');
        // Named apart from daily-tracker.*: each has a sidebar entry of its own.
        Route::get('/daily-tracker/opening', OpeningList::class)->name('tracker-opening')->middleware('can:pallet.opening');
        Route::get('/daily-tracker/opening/new', OpeningForm::class)->name('tracker-opening.create')->middleware('can:pallet.opening');
        Route::get('/daily-tracker/adjustment', AdjustmentForm::class)->name('tracker-adjustment')->middleware('can:pallet.adjust');
        Route::get('/daily-tracker/month-close', MonthClose::class)->name('tracker-month-close')->middleware('can:pallet.close');
        Route::get('/daily-tracker/{movement}', MovementPage::class)->name('daily-tracker.show')->whereNumber('movement');
        Route::get('/daily-tracker/{movement}/edit', MovementForm::class)->name('daily-tracker.edit')->whereNumber('movement')->middleware('can:pallet.edit');
    });

    // Excel import (staged: upload, check, import). Each kind checks its own permissions too.
    Route::middleware('can:product.import')->group(function () {
        Route::get('/imports', ImportList::class)->name('imports');
        Route::get('/imports/new/{type}', ImportUpload::class)->name('imports.create')->where('type', '[a-z-]+');
        Route::get('/imports/template/{type}', [ImportFileController::class, 'template'])->name('imports.template')->where('type', '[a-z-]+');
        Route::get('/imports/{job}', ImportJobPage::class)->name('imports.show')->whereNumber('job');
        Route::get('/imports/{job}/errors', [ImportFileController::class, 'errors'])->name('imports.errors')->whereNumber('job');
    });

    Route::middleware('can:product.manage')->group(function () {
        Route::get('/items', ItemList::class)->name('items');
        Route::get('/items/new', ItemForm::class)->name('items.create');
        Route::get('/items/{product}/edit', ItemForm::class)->name('items.edit')->whereNumber('product');
    });

    // Placeholders until each screen is built.
    $built = ['home', 'dashboard', 'settings', 'items', 'imports', 'stock', 'stock-by-expiry', 'reports', 'trips', 'daily-tracker', 'tracker-opening', 'tracker-adjustment', 'tracker-month-close', ...array_column(config('transactions.types'), 'slug'), ...array_column(config('transactions.drafts'), 'slug')];

    foreach (Sidebar::flatItems() as $item) {
        if (isset($item['route']) && ! in_array($item['route'], $built, true)) {
            Route::get('/'.$item['route'], PageController::class)
                ->name($item['route'])
                ->middleware('can:'.$item['permission']);
        }
    }
});
