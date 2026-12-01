<?php

/*
 * A pending payment of a knowledge store gets one automatic reminder when
 * the strategy (the product's active guided funnel version) configures it:
 * its own text or the Core's, after its hours of silence and inside
 * WhatsApp's window. Never for a payment that moved on, nor to a customer a
 * human took, who asked to stop or refused. One attempt per payment,
 * reserved just before the send; a failed send is never retried (WhatsApp may
 * have taken it). WhatsApp is simulated (Http::fake).
 */

use App\Filament\Resources\Products\Pages\EditGuidedFunnel;
use App\Jobs\SendPaymentReminder;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Store;
use App\Models\Topic;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Platform\Commerce\CommerceResponder;
use App\Platform\Commerce\StoreMessenger;
use App\Platform\Funnel\FunnelDefinition;
use App\Platform\Funnel\GuidedFunnel;
use App\Platform\Funnel\SalesFunnelVersions;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

const PR_PHONE = '573006667788';

beforeEach(function () {
    // 10:00 in Bogotá: six hours later is still within the allowed hours.
    $this->travelTo(Carbon::parse('2026-11-26 15:00:00', 'UTC'));
    $this->whatsAppDown = false;

    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/messages')) {
            return $this->whatsAppDown ? Http::response(['error' => 'down'], 500) : Http::response(['messages' => [['id' => 'wamid.out.'.Str::random(8)]]]);
        }

        return Http::response(['events_received' => 1]);
    });

    Queue::fake([SendPaymentReminder::class]);

    $this->store = makeStore(['conversation_mode' => Store::MODE_KNOWLEDGE, 'payment_instructions' => 'Nequi 3001234567']);
    [$this->product, $this->plan] = prProduct($this->store);
    $this->customer = Customer::create(['store_id' => $this->store->id, 'customer_phone' => PR_PHONE]);

    // The strategy turns it on: six hours, the Core's text.
    prPublish(['after_hours' => 6]);
});

/** Publishes a guided version of the product with this reminder, or none. */
function prPublish(?array $reminder, ?Product $product = null): void
{
    app(SalesFunnelVersions::class)->publish($product ?? test()->product, GuidedFunnel::definition('INSTRUCCION', 3, null, 2, null, $reminder));
}

/** @return array{0: Product, 1: Plan} */
function prProduct(Store $store): array
{
    Topic::firstOrCreate(['store_id' => $store->id, 'key' => 'tema'], ['label' => 'Tema', 'instructions' => 'INSTRUCCIONES-TEMA']);
    $product = Product::create([
        'store_id' => $store->id, 'domain_key' => 'tema', 'name' => 'Asesor', 'description' => 'Servicio', 'price' => 0, 'stock' => 1,
        'access_mode' => Product::ACCESS_SUBSCRIPTION,
    ]);

    return [$product, Plan::create(['product_id' => $product->id, 'name' => 'Mensual', 'price' => 19900, 'duration_days' => 30])];
}

/** The customer chose a plan: their message arrived (the webhook stamps it) and the payment started. */
function prStart(?Customer $customer = null, ?Plan $plan = null): Payment
{
    $customer ??= test()->customer;
    Conversation::updateOrCreate(['store_id' => $customer->store_id, 'customer_phone' => $customer->customer_phone], ['last_session_at' => now()]);
    WhatsAppMessage::create(['store_id' => $customer->store_id, 'customer_phone' => $customer->customer_phone, 'role' => 'user', 'content' => 'Quiero el plan mensual']);

    return Payment::start($customer, $plan ?? test()->plan, now()->addHours(CommerceResponder::PAYMENT_WINDOW_HOURS));
}

function prSay(string $body): void
{
    Conversation::where('store_id', test()->store->id)->where('customer_phone', PR_PHONE)->update(['last_session_at' => now()]);
    WhatsAppMessage::create(['store_id' => test()->store->id, 'customer_phone' => PR_PHONE, 'role' => 'user', 'content' => $body]);
}

/** @return list<SendPaymentReminder> */
function prJobs(): array
{
    return Queue::pushed(SendPaymentReminder::class)->values()->all();
}

function prRun(?SendPaymentReminder $job = null): SendPaymentReminder
{
    $jobs = prJobs();
    $job ??= end($jobs);
    $job->withFakeQueueInteractions();
    $job->handle(app(StoreMessenger::class), app(CommerceResponder::class));

    return $job;
}

function prReminders(): int
{
    return collect(sentWhatsAppTexts())->filter(fn ($r) => $r->data()['to'] === PR_PHONE && str_contains($r->data()['text']['body'], 'sigue pendiente'))->count();
}

function prReminderText(Payment $payment): string
{
    return app(CommerceResponder::class)->paymentReminder($payment->store, $payment->product, $payment);
}

function prExpectSkipped(string $reason): void
{
    Log::shouldHaveReceived('info')->with('PAYMENT_REMINDER_SKIPPED', Mockery::on(fn (array $context) => $context['reason'] === $reason));
}

describe('scheduling', function () {
    it('queues one reminder when the payment starts, after the configured hours', function () {
        $payment = prStart();

        expect(prJobs())->toHaveCount(1)
            ->and(prJobs()[0]->paymentId)->toBe($payment->id)
            ->and(prJobs()[0]->delay->equalTo(now()->addHours(6)))->toBeTrue();
    });

    it('takes the hours from the strategy', function () {
        prPublish(['after_hours' => 2]);

        prStart();

        expect(prJobs()[0]->delay->equalTo(now()->addHours(2)))->toBeTrue();
    });

    it('moves a reminder due in the quiet hours to their end', function () {
        // 19:00 in Bogotá: six hours later is 01:00, so it goes at 08:00.
        $this->travelTo(Carbon::parse('2026-11-27 00:00:00', 'UTC'));

        prStart();

        expect(prJobs()[0]->delay->equalTo(Carbon::parse('2026-11-27 13:00:00', 'UTC')))->toBeTrue();
    });

    it('is off for a strategy without it, as every version published before', function () {
        prPublish(null);

        prStart();

        expect(prJobs())->toBe([]);
    });

    it('is off for a product without an active funnel', function () {
        app(SalesFunnelVersions::class)->deactivate($this->product);

        prStart();

        expect(prJobs())->toBe([]);
    });

    it('never queues one for a sales store', function () {
        $sales = makeStore(['conversation_mode' => Store::MODE_SALES]);
        [$product, $plan] = prProduct($sales);
        prPublish(['after_hours' => 6], $product);

        prStart(Customer::create(['store_id' => $sales->id, 'customer_phone' => PR_PHONE]), $plan);

        expect(prJobs())->toBe([]);
    });

    it('never sends for a store that is in sales mode when it runs', function () {
        $payment = prStart();
        $this->store->update(['conversation_mode' => Store::MODE_SALES]);
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        expect(prReminders())->toBe(0)->and($payment->fresh()->payment_reminder_attempted_at)->toBeNull();
        prExpectSkipped('not_applicable');
    });
});

describe('the strategy', function () {
    it('sends its own message instead of the Core one', function () {
        prPublish(['after_hours' => 6, 'message' => 'MENSAJE-DE-LA-ESTRATEGIA']);
        $payment = prStart();
        $this->travel(6)->hours();

        prRun();

        $sent = collect(sentWhatsAppTexts())->filter(fn ($r) => $r->data()['to'] === PR_PHONE)->values();

        expect($sent)->toHaveCount(1)
            ->and($sent[0]->data()['text']['body'])->toBe('MENSAJE-DE-LA-ESTRATEGIA')
            ->and($payment->fresh()->payment_reminder_attempted_at)->not->toBeNull();
    });

    it('follows a version published meanwhile: turned off, it sends nothing', function () {
        $payment = prStart();
        prPublish(null);
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        expect(prReminders())->toBe(0)->and($payment->fresh()->payment_reminder_attempted_at)->toBeNull();
        prExpectSkipped('disabled');
    });

    it('follows a version published meanwhile: more hours, it waits for them', function () {
        $payment = prStart();
        prPublish(['after_hours' => 10]);
        $this->travel(6)->hours();

        prRun();

        expect(prReminders())->toBe(0)->and(prJobs())->toHaveCount(2)
            ->and(prJobs()[1]->delay->equalTo($payment->created_at->copy()->addHours(10)))->toBeTrue();

        $this->travel(4)->hours();
        prRun(prJobs()[1]);

        expect(prReminders())->toBe(1);
    });

    it('checks the reminder when the version is published', function (array $reminder) {
        $definition = GuidedFunnel::definition('INSTRUCCION', 3) + ['payment_reminder' => $reminder];

        expect(fn () => FunnelDefinition::fromArray($definition))->toThrow(InvalidArgumentException::class);
    })->with([
        'sin horas' => [[]],
        'cero horas' => [['after_hours' => 0]],
        'fuera de la ventana' => [['after_hours' => 24]],
        'horas en texto' => [['after_hours' => '6']],
        'mensaje vacio' => [['after_hours' => 6, 'message' => '  ']],
        'mensaje largo' => [['after_hours' => 6, 'message' => str_repeat('a', GuidedFunnel::MAX_PAYMENT_REMINDER_LENGTH + 1)]],
    ]);

    it('belongs to a guided funnel only', function () {
        $stages = ['name' => 'N', 'goal' => 'G', 'stages' => [['key' => 'a', 'type' => 'ai', 'goal' => 'g', 'instructions' => 'i']], 'payment_reminder' => ['after_hours' => 6]];

        expect(fn () => FunnelDefinition::fromArray($stages))->toThrow(InvalidArgumentException::class);
    });
});

describe('the funnel editor', function () {
    beforeEach(function () {
        $this->actingAs(User::factory()->create(['store_id' => $this->store->id, 'is_super_admin' => false]));
    });

    $page = fn () => Livewire::test(EditGuidedFunnel::class, ['record' => test()->product->getRouteKey()]);

    it('opens with the active version reminder', function () use ($page) {
        prPublish(['after_hours' => 8, 'message' => 'RECUERDA']);

        $page()
            ->assertFormSet(['payment_reminder_enabled' => true, 'payment_reminder_hours' => 8, 'payment_reminder_message' => 'RECUERDA'])
            ->assertFormFieldVisible('payment_reminder_hours');
    });

    it('opens a version without it turned off, with its fields hidden', function () use ($page) {
        prPublish(null);

        $page()
            ->assertFormSet(['payment_reminder_enabled' => false])
            ->assertFormFieldHidden('payment_reminder_hours')
            ->assertFormFieldHidden('payment_reminder_message');
    });

    it('publishes it as part of a new version', function () use ($page) {
        $page()
            ->fillForm(['instructions' => 'Vende.', 'free_replies' => 3, 'payment_reminder_enabled' => true, 'payment_reminder_hours' => 4, 'payment_reminder_message' => 'RECUERDA'])
            ->callAction('publish', data: ['confirmed' => true])
            ->assertHasNoActionErrors();

        expect(GuidedFunnel::paymentReminder($this->product->fresh()->activeFunnel()->definition))->toBe(['after_hours' => 4, 'message' => 'RECUERDA']);
    });

    it('publishes it with the Core text when the message is empty, and without it when turned off', function () use ($page) {
        $page()
            ->fillForm(['instructions' => 'Vende.', 'free_replies' => 3, 'payment_reminder_enabled' => true, 'payment_reminder_hours' => 6, 'payment_reminder_message' => ''])
            ->callAction('publish', data: ['confirmed' => true]);

        expect(GuidedFunnel::paymentReminder($this->product->fresh()->activeFunnel()->definition))->toBe(['after_hours' => 6, 'message' => null]);

        $page()
            ->fillForm(['instructions' => 'Vende.', 'free_replies' => 3, 'payment_reminder_enabled' => false])
            ->callAction('publish', data: ['confirmed' => true]);

        expect($this->product->fresh()->activeFunnel()->definition)->not->toHaveKey('payment_reminder');
    });

    it('refuses hours outside the WhatsApp window', function () use ($page) {
        $page()
            ->fillForm(['instructions' => 'Vende.', 'free_replies' => 3, 'payment_reminder_enabled' => true, 'payment_reminder_hours' => 24])
            ->callAction('checkDefinition')
            ->assertHasFormErrors(['payment_reminder_hours' => 'max']);
    });
});

describe('sending', function () {
    it('sends the Core reminder of a pending payment and records it', function () {
        $payment = prStart();
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        Log::shouldHaveReceived('info')->with('PAYMENT_REMINDER_SENT', Mockery::on(fn (array $context) => $context['payment_id'] === $payment->id && str_starts_with($context['wamid'], 'wamid.out.')));
        Log::shouldNotHaveReceived('warning', ['PAYMENT_REMINDER_FAILED', Mockery::any()]);

        $sent = collect(sentWhatsAppTexts())->filter(fn ($r) => $r->data()['to'] === PR_PHONE)->values();

        expect($sent)->toHaveCount(1)
            ->and($sent[0]->data()['text']['body'])->toBe(prReminderText($payment))
            ->and($payment->fresh()->payment_reminder_attempted_at)->not->toBeNull()
            ->and(WhatsAppMessage::where('customer_phone', PR_PHONE)->where('role', 'assistant')->where('content', prReminderText($payment))->whereNotNull('wamid')->count())->toBe(1);
    });

    it('never sends a second one, run again or duplicated', function () {
        prStart();
        $this->travel(6)->hours();

        $job = prJobs()[0];
        prRun($job);
        prRun(new SendPaymentReminder($job->paymentId, $job->dueAt));
        prRun($job);

        expect(prReminders())->toBe(1);
    });

    it('is never queued for retries', function () {
        expect((new SendPaymentReminder(1, '2026-11-26 21:00:00'))->tries)->toBe(1);
    });

    it('sends nothing when another job reserved the payment after it was checked', function () {
        $payment = prStart();
        $this->travel(6)->hours();
        Log::spy();
        $reservedBy = now()->subMinute()->startOfSecond();

        // Between this job's checks and its reservation, another job reserves the payment.
        $messenger = Mockery::mock(StoreMessenger::class)->makePartial();
        $messenger->shouldReceive('windowOpen')->andReturnUsing(function () use ($payment, $reservedBy) {
            Payment::whereKey($payment->id)->update(['payment_reminder_attempted_at' => $reservedBy]);

            return true;
        });
        $messenger->shouldNotReceive('sendInWindow');

        $job = prJobs()[0];
        $job->withFakeQueueInteractions();
        $job->handle($messenger, app(CommerceResponder::class));

        expect(prReminders())->toBe(0)
            // The other job's reservation stays as it was.
            ->and($payment->fresh()->payment_reminder_attempted_at->equalTo($reservedBy))->toBeTrue();
        prExpectSkipped('not_reserved');
    });

    it('sends nothing when the payment moved on after it was checked', function () {
        $payment = prStart();
        $this->travel(6)->hours();
        Log::spy();

        // The receipt arrives between this job's checks and its reservation.
        $messenger = Mockery::mock(StoreMessenger::class)->makePartial();
        $messenger->shouldReceive('windowOpen')->andReturnUsing(function () use ($payment) {
            Payment::whereKey($payment->id)->update(['receipt_submitted_at' => now()]);

            return true;
        });
        $messenger->shouldNotReceive('sendInWindow');

        $job = prJobs()[0];
        $job->withFakeQueueInteractions();
        $job->handle($messenger, app(CommerceResponder::class));

        expect(prReminders())->toBe(0)->and($payment->fresh()->payment_reminder_attempted_at)->toBeNull();
        prExpectSkipped('not_reserved');
    });

    it('does nothing when run before its time, without queueing itself again', function () {
        $payment = prStart();
        $this->travel(1)->hours();

        prRun();

        expect(prReminders())->toBe(0)->and(prJobs())->toHaveCount(1)->and($payment->fresh()->payment_reminder_attempted_at)->toBeNull();
    });
});

describe('a failed send', function () {
    it('is reserved, logged as failed, never retried and records no message', function () {
        $payment = prStart();
        $this->travel(6)->hours();
        $this->whatsAppDown = true;
        Log::spy();

        $job = prRun();

        $job->assertNotReleased();
        expect(prReminders())->toBe(1)
            // The attempt is reserved; nothing says it was delivered.
            ->and($payment->fresh()->payment_reminder_attempted_at)->not->toBeNull()
            ->and(WhatsAppMessage::where('customer_phone', PR_PHONE)->where('role', 'assistant')->count())->toBe(0);
        Log::shouldHaveReceived('warning')->with('PAYMENT_REMINDER_FAILED', Mockery::on(fn (array $context) => $context['payment_id'] === $payment->id));
        Log::shouldNotHaveReceived('info', ['PAYMENT_REMINDER_SENT', Mockery::any()]);
    });

    it('sends nothing on a second run, even once WhatsApp is back', function () {
        $payment = prStart();
        $this->travel(6)->hours();
        $this->whatsAppDown = true;
        $job = prJobs()[0];
        prRun($job);

        $this->whatsAppDown = false;
        $this->travel(5)->minutes();
        Log::spy();
        prRun($job);
        prRun(new SendPaymentReminder($job->paymentId, $job->dueAt));

        // Only the one refused request: WhatsApp may have taken it, so it is never repeated.
        expect(prReminders())->toBe(1)
            ->and(WhatsAppMessage::where('customer_phone', PR_PHONE)->where('role', 'assistant')->count())->toBe(0);
        prExpectSkipped('already_attempted');
    });
});

describe('a payment that moved on', function () {
    it('gets no reminder', function (Closure $change, string $reason) {
        $payment = prStart();
        $change($payment);
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        expect(prReminders())->toBe(0)->and($payment->fresh()->payment_reminder_attempted_at)->toBeNull();
        prExpectSkipped($reason);
    })->with([
        'con comprobante' => [fn (Payment $p) => $p->update(['status' => Payment::STATUS_UNDER_REVIEW, 'receipt_submitted_at' => now()]), Payment::STATUS_UNDER_REVIEW],
        'comprobante sin revisar aún' => [fn (Payment $p) => $p->update(['receipt_submitted_at' => now()]), 'receipt'],
        'confirmado' => [function (Payment $p) {
            $p->update(['status' => Payment::STATUS_UNDER_REVIEW, 'receipt_submitted_at' => now()]);
            $p->update(['status' => Payment::STATUS_CONFIRMED, 'reviewed_at' => now()]);
        }, Payment::STATUS_CONFIRMED],
        'rechazado' => [function (Payment $p) {
            $p->update(['status' => Payment::STATUS_UNDER_REVIEW, 'receipt_submitted_at' => now()]);
            $p->update(['status' => Payment::STATUS_REJECTED, 'reviewed_at' => now()]);
        }, Payment::STATUS_REJECTED],
        'sustituido por otro plan' => [fn (Payment $p) => $p->update(['status' => Payment::STATUS_EXPIRED]), Payment::STATUS_EXPIRED],
    ]);

    it('gets none once its window is over', function () {
        $payment = prStart();
        $payment->update(['expires_at' => now()->addHours(3)]);
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        expect(prReminders())->toBe(0);
        prExpectSkipped('expired');
    });
});

describe('the customer', function () {
    it('gets none while a human operator took the conversation', function () {
        prStart();
        Lead::create(['store_id' => $this->store->id, 'customer_phone' => PR_PHONE, 'customer_name' => 'Unknown', 'summary' => 'x', 'bot_active' => false]);
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        expect(prReminders())->toBe(0);
        prExpectSkipped('human');
    });

    it('gets none after asking to stop, now or before', function (Closure $stop) {
        prStart();
        $stop();
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        expect(prReminders())->toBe(0);
        prExpectSkipped('opted_out');
    })->with([
        'en este pago' => [fn () => prSay('Dame de baja')],
        'antes, para siempre' => [fn () => Conversation::where('customer_phone', PR_PHONE)->update(['reactivation_opted_out_at' => now()])],
    ]);

    it('gets none after refusing', function () {
        prStart();
        $this->travel(1)->hours();
        prSay('No me interesa');
        $this->travel(6)->hours();
        Log::spy();

        prRun(new SendPaymentReminder(prJobs()[0]->paymentId, now()->format('Y-m-d H:i:s')));

        expect(prReminders())->toBe(0);
        prExpectSkipped('declined');
    });

    it('gets none once the window is closed', function () {
        $payment = prStart();
        // The last message that opened the window is older than the payment (an edge, but the window decides).
        Conversation::where('customer_phone', PR_PHONE)->update(['last_session_at' => now()->subHours(20)]);
        $this->travel(6)->hours();
        Log::spy();

        prRun();

        expect(prReminders())->toBe(0)->and($payment->fresh()->payment_reminder_attempted_at)->toBeNull();
        prExpectSkipped('window_closed');
    });

    it('who wrote again is reminded only after silence again, counted from that message', function () {
        $payment = prStart();
        $this->travel(2)->hours();
        prSay('Ya casi, déjame revisar');
        $wroteAt = now()->copy();
        // The chat answered something else: it does not count as the reminder.
        WhatsAppMessage::create(['store_id' => $this->store->id, 'customer_phone' => PR_PHONE, 'role' => 'assistant', 'content' => 'Claro, aquí estoy.']);
        $this->travel(4)->hours();

        prRun();

        expect(prReminders())->toBe(0)->and(prJobs())->toHaveCount(2)
            ->and(prJobs()[1]->delay->equalTo($wroteAt->copy()->addHours(6)))->toBeTrue();

        $this->travel(2)->hours();
        prRun(prJobs()[1]);

        expect(prReminders())->toBe(1)->and($payment->fresh()->payment_reminder_attempted_at)->not->toBeNull();
    });

    it('who the chat already reminded since their last message gets no second one', function () {
        $payment = prStart();
        $this->travel(2)->hours();
        prSay('¿Cómo era?');
        WhatsAppMessage::create(['store_id' => $this->store->id, 'customer_phone' => PR_PHONE, 'role' => 'assistant', 'content' => "Te respondo.\n\n".prReminderText($payment)]);
        $this->travel(6)->hours();
        Log::spy();

        prRun(new SendPaymentReminder($payment->id, now()->format('Y-m-d H:i:s')));

        expect(prReminders())->toBe(0);
        prExpectSkipped('reminded_in_conversation');
    });
});
