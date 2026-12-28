<?php

use App\Actions\Invoices\GenerateInvoicePdf;
use App\Actions\Reminders\ForceSendReminder;
use App\Jobs\GenerateInvoicePdfArtifact;
use App\Models\Lease;
use App\Models\Setting;
use App\Services\Invoices\InvoicePdfArtifact;
use App\Services\Localization\ApplicationLocale;
use App\Services\Payments\MoneyConverter;

test('only English locale identifiers are supported', function () {
    $locale = app(ApplicationLocale::class);

    expect($locale->normalize('en-US'))->toBe('en')
        ->and($locale->normalize('id_ID'))->toBeNull()
        ->and($locale->normalize('fr'))->toBeNull()
        ->and($locale->normalize(['id']))->toBeNull()
        ->and($locale->resolve(['id']))->toBe('en')
        ->and($locale->options())->toBe(['en' => 'English']);
});

test('http requests use only English even with a legacy saved locale', function () {
    Setting::set('locale', 'id');

    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('app.locale', 'en')
            ->where('app.intl_locale', 'en-US')
            ->where('app.locales', ['en' => 'English'])
            ->where('setting.locale', 'en')
            ->where('i18n.locale', 'en')
            ->where('i18n.messages', [])
            ->where('i18n.fallback', [])
        );
});

test('unsupported installation locales fall back to english', function () {
    Setting::set('locale', 'fr');

    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('app.locale', 'en')
            ->where('app.intl_locale', 'en-US')
            ->where('i18n.locale', 'en')
        );
});

test('manual reminder actions always use English', function () {
    Setting::set('locale', 'id');
    app()->setLocale('id');

    $result = app(ForceSendReminder::class)->execute(Lease::factory()->create());

    expect($result)->toBe('all_paid')
        ->and(app()->getLocale())->toBe('en');
});

test('direct money formatting uses English for a legacy saved locale', function () {
    Setting::set('locale', 'id');
    app()->setLocale('en');

    expect((new MoneyConverter)->format('1500000', 'USD'))
        ->toBe('$1,500,000.00')
        ->and(app(MoneyConverter::class)->format('1500000', 'USD', 'id'))->toBe('$1,500,000.00');
});

test('invoice PDF jobs restore the worker locale', function () {
    Setting::set('invoice_pdf_enabled', false, 'boolean');
    Setting::set('locale', 'id');
    app()->setLocale('en');

    (new GenerateInvoicePdfArtifact(0, ''))->handle(
        app(InvoicePdfArtifact::class),
        app(GenerateInvoicePdf::class),
        app(ApplicationLocale::class),
    );

    expect(app()->getLocale())->toBe('en');
});
