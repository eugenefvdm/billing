<?php

use Eugenefvdm\Billing\Enums\InvoiceStatus;
use Eugenefvdm\Billing\Invoice;
use Eugenefvdm\Billing\PayfastItn;
use Eugenefvdm\Billing\Receipt;
use Eugenefvdm\Billing\Subscription;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\FeatureTestCase;
use Tests\Fixtures\User;

uses(FeatureTestCase::class);

beforeEach(function () {
    config([
        'app.url' => 'https://billing.test',
        'billing.payfast.test_mode' => false,
        'billing.payfast.merchant_id' => '10000100',
        'billing.payfast.passphrase' => 'jt7NOE43FZPn',
        'billing.payfast.itn_trusted_ips' => ['127.0.0.1', '::1'],
    ]);
});

it('rejects a forged Payfast notification and leaves the invoice unpaid', function () {
    $invoice = unpaidInvoice();

    $this->post('/payfast/notify', [
        'payment_status' => 'COMPLETE',
        'amount_gross' => '1.00',
        'm_payment_id' => 'forged-1',
        'pf_payment_id' => '1',
        'custom_str1' => User::class,
        'custom_int1' => (string) $invoice->billable_id,
        'custom_str3' => 'invoice:'.$invoice->uuid,
    ])->assertStatus(400);

    expect($invoice->fresh()->isPaid())->toBeFalse()
        ->and($invoice->fresh()->paid_at)->toBeNull()
        ->and(Receipt::count())->toBe(0);
});

it('marks an invoice paid when the Payfast notification is confirmed', function () {
    $invoice = unpaidInvoice();

    Http::fake([
        (new PayfastItn)->validateUrl() => Http::response('VALID', 200),
    ]);

    $this->post('/payfast/notify', signedItn($invoice))
        ->assertOk();

    expect($invoice->fresh()->isPaid())->toBeTrue()
        ->and(Receipt::count())->toBe(1);
});

it('rejects a confirmed Payfast notification when the amount does not match the invoice', function () {
    $invoice = unpaidInvoice();

    Http::fake([
        (new PayfastItn)->validateUrl() => Http::response('VALID', 200),
    ]);

    $this->post('/payfast/notify', signedItn($invoice, [
        'amount_gross' => '1.00',
    ]))->assertStatus(400);

    expect($invoice->fresh()->isPaid())->toBeFalse()
        ->and(Receipt::count())->toBe(0);
});

it('rejects a signed Payfast notification that Payfast does not confirm', function () {
    $invoice = unpaidInvoice();

    Http::fake([
        (new PayfastItn)->validateUrl() => Http::response('INVALID', 200),
    ]);

    $this->post('/payfast/notify', signedItn($invoice))
        ->assertStatus(400);

    expect($invoice->fresh()->isPaid())->toBeFalse();
});

it('rejects a signed Payfast notification from an unknown source', function () {
    config(['billing.payfast.itn_trusted_ips' => []]);

    $invoice = unpaidInvoice();

    Http::fake([
        (new PayfastItn)->validateUrl() => Http::response('VALID', 200),
    ]);

    $this->post('/payfast/notify', signedItn($invoice))
        ->assertStatus(400);

    Http::assertNothingSent();
    expect($invoice->fresh()->isPaid())->toBeFalse();
});

it('rejects a forged subscription notification', function () {
    $before = Subscription::count();

    $this->post('/payfast/notify', [
        'payment_status' => 'COMPLETE',
        'token' => 'forged-token',
        'amount_gross' => '1.00',
        'merchant_id' => '10000100',
    ])->assertStatus(400);

    expect(Subscription::count())->toBe($before);
});

it('does not redirect a Payfast return to another host', function () {
    $this->get('/payfast/return?return_to='.urlencode('https://evil.example/phish'))
        ->assertRedirect('/');

    $this->get('/payfast/return?return_to='.urlencode('//evil.example'))
        ->assertRedirect('/');
});

it('redirects a Payfast return back to this application', function () {
    $this->get('/payfast/return?return_to='.urlencode('https://billing.test/user/billing'))
        ->assertRedirect('https://billing.test/user/billing');

    $this->get('/payfast/return?return_to='.urlencode('/user/billing'))
        ->assertRedirect('/user/billing');
});

it('does not redirect an invoice cancel link to another host', function () {
    $invoice = unpaidInvoice();

    $this->get('/invoices/'.$invoice->uuid.'/cancel?custom_str4='.urlencode('https://evil.example/phish'))
        ->assertRedirect(route('user.billing', ['payment_cancelled' => 1]));
});

it('does not publish the Payfast test endpoint', function () {
    $this->get('/payfast/notify/test')->assertNotFound();
});

function unpaidInvoice(): Invoice
{
    $billable = User::create([
        'email' => Str::uuid().'@payfast-test.com',
        'name' => 'Taylor Otwell',
        'password' => 'secret',
    ]);

    return Invoice::create([
        'billable_type' => User::class,
        'billable_id' => $billable->id,
        'uuid' => (string) Str::uuid(),
        'status' => InvoiceStatus::Unpaid,
        'subtotal' => 199000,
        'total' => 199000,
    ]);
}

function signedItn(Invoice $invoice, array $overrides = []): array
{
    $payload = array_merge([
        'm_payment_id' => 'inv-'.$invoice->id,
        'pf_payment_id' => '1001',
        'payment_status' => 'COMPLETE',
        'item_name' => 'Invoice '.$invoice->id,
        'item_description' => 'Invoice',
        'amount_gross' => number_format($invoice->total / 100, 2, '.', ''),
        'amount_fee' => '-1.00',
        'amount_net' => number_format(($invoice->total / 100) - 1, 2, '.', ''),
        'custom_str1' => User::class,
        'custom_int1' => (string) $invoice->billable_id,
        'custom_str3' => 'invoice:'.$invoice->uuid,
        'merchant_id' => (string) config('billing.payfast.merchant_id'),
    ], $overrides);

    $payload['signature'] = (new PayfastItn)->sign(
        $payload,
        (string) config('billing.payfast.passphrase')
    );

    return $payload;
}
