<?php

/*
 * Phase 3 instrumentation: the turn that creates a product's funnel state
 * stamps how the conversation entered it (version, entry message, earlier
 * messages, Click-to-WhatsApp referral), once; a payment keeps the funnel
 * version it started with; the conversion measurement reads a stamp as
 * recorded and keeps deducing for states without one.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Jobs\SendProspectReactivation;
use App\Models\Conversation;
use App\Models\ConversationFunnelState;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\SalesFunnel;
use App\Models\Store;
use App\Models\Topic;
use App\Models\WhatsAppMessage;
use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Funnel\FunnelEntry;
use App\Platform\Funnel\FunnelStates;
use App\Platform\Funnel\GuidedFunnel;
use App\Platform\Funnel\SalesFunnelVersions;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

const FET_PHONE = '573004440001';

beforeEach(function () {
    $this->travelTo('2026-11-28 15:00:00');
    Queue::fake([SendProspectReactivation::class]);

    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'api.openai.com')) {
            return Http::response(['choices' => [['message' => ['content' => json_encode(['reply' => 'RESPUESTA-DEL-MODELO', 'intent' => null, 'confidence' => 0.0, 'question' => 'contenido'])]]]]);
        }

        return Http::response(['messages' => [['id' => 'wamid.out.'.Str::random(8)]]]);
    });

    $this->store = makeStore(['conversation_mode' => Store::MODE_KNOWLEDGE, 'payment_instructions' => 'INSTRUCCIONES-PAGO']);
    $this->product = fetProduct($this->store, 'Asesor', 'PRESENTACION-DEL-PRODUCTO');
    $this->funnel = app(SalesFunnelVersions::class)->publish($this->product, GuidedFunnel::definition('INSTRUCCION', 2));
});

function fetProduct(Store $store, string $name, ?string $opening): Product
{
    Topic::firstOrCreate(['store_id' => $store->id, 'key' => 'tema'], ['label' => 'Tema', 'instructions' => 'INSTRUCCIONES-TEMA']);
    $product = Product::create([
        'store_id' => $store->id, 'domain_key' => 'tema', 'name' => $name, 'description' => 'DESCRIPCION', 'price' => 0, 'stock' => 1,
        'access_mode' => Product::ACCESS_SUBSCRIPTION, 'opening_message' => $opening,
    ]);
    Plan::create(['product_id' => $product->id, 'name' => 'Mensual', 'price' => 19900, 'duration_days' => 30]);

    return $product;
}

/** What the webhook does (the message's arrival), then the processing of the message. */
function fetSay(string $body, string $wamid, ?array $referral = null, ?Product $product = null): void
{
    Conversation::updateOrCreate(['store_id' => test()->store->id, 'customer_phone' => FET_PHONE], ['last_session_at' => now()]);
    ProcessWhatsAppMessage::dispatchSync(
        store: test()->store->fresh(), from: FET_PHONE, messageBody: $body, phoneId: $wamid, messageType: 'text',
        productContext: ($product ?? test()->product)->id, referral: $referral,
    );
    test()->travel(5)->seconds();
}

function fetState(?Product $product = null): ConversationFunnelState
{
    return ConversationFunnelState::where('product_id', ($product ?? test()->product)->id)->sole();
}

describe('the entry stamp', function () {
    it('stamps a new prospect\'s entry from an ad: version, message, referral', function () {
        fetSay('Quiero conocer el asesor', 'wamid.in.1', ['source_id' => '120211', 'source_type' => 'ad', 'ctwa_clid' => 'clid-abc']);

        $state = fetState();
        $message = WhatsAppMessage::where('role', 'user')->where('wamid', 'wamid.in.1')->sole();

        expect($state->entry_sales_funnel_id)->toBe($this->funnel->id)
            ->and($state->entry_message_id)->toBe($message->id)
            ->and($state->entry_wamid)->toBe('wamid.in.1')
            ->and($state->entry_prior_user_messages)->toBe(0)
            ->and($state->entry_referral_source_id)->toBe('120211')
            ->and($state->entry_referral_source_type)->toBe('ad')
            ->and($state->entry_ctwa_clid)->toBe('clid-abc')
            ->and($state->entry_stamped_at)->not->toBeNull()
            ->and($message->status)->toBeNull();
    });

    it('counts the customer\'s earlier messages to the store: a previous contact', function () {
        WhatsAppMessage::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE, 'role' => 'user', 'content' => 'Hola, ¿qué venden?']);
        WhatsAppMessage::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE, 'role' => 'assistant', 'content' => 'Lista']);
        $this->travel(1)->hours();

        fetSay('Quiero conocer el asesor', 'wamid.in.2');

        expect(fetState()->entry_prior_user_messages)->toBe(1)
            ->and(fetState()->entry_referral_source_id)->toBeNull();
    });

    it('stamps a state created before its message was saved (no opening: the model turn creates it first)', function () {
        $silent = fetProduct($this->store, 'Sin presentación', null);
        $funnel = app(SalesFunnelVersions::class)->publish($silent, GuidedFunnel::definition('INSTRUCCION', 2));

        fetSay('¿Cómo funciona?', 'wamid.in.3', product: $silent);

        $state = fetState($silent);

        expect($state->entry_sales_funnel_id)->toBe($funnel->id)
            ->and($state->entry_prior_user_messages)->toBe(0)
            ->and($state->entry_message_id)->toBe(WhatsAppMessage::where('role', 'user')->where('wamid', 'wamid.in.3')->value('id'))
            ->and($state->entry_stamped_at)->not->toBeNull();
    });

    it('records when the presentation went out, once, and nothing when there is none', function () {
        fetSay('Quiero conocer el asesor', 'wamid.in.1');
        $sent = fetState()->opening_sent_at;

        fetSay('Cuéntame más', 'wamid.in.2');

        $silent = fetProduct($this->store, 'Sin presentación', null);
        app(SalesFunnelVersions::class)->publish($silent, GuidedFunnel::definition('INSTRUCCION', 2));
        fetSay('¿Cómo funciona?', 'wamid.in.3', product: $silent);

        expect($sent)->not->toBeNull()
            ->and(fetState()->opening_sent_at)->toBe($sent)
            ->and(fetState($silent)->opening_sent_at)->toBeNull();
    });

    it('never stamps again: a later message, a retry of the entry or another call', function () {
        fetSay('Quiero conocer el asesor', 'wamid.in.1', ['source_id' => '120211', 'source_type' => 'ad']);
        $first = fetState()->only(['entry_sales_funnel_id', 'entry_message_id', 'entry_wamid', 'entry_prior_user_messages', 'entry_referral_source_id', 'entry_stamped_at']);

        fetSay('Cuéntame más', 'wamid.in.4', ['source_id' => '999', 'source_type' => 'post']);
        fetSay('Quiero conocer el asesor', 'wamid.in.1', ['source_id' => '120211', 'source_type' => 'ad']);
        $again = app(FunnelStates::class)->stampEntry(Conversation::sole(), $this->product, $this->funnel, new FunnelEntry('wamid.otro', 7, null));

        expect($again)->toBeFalse()
            ->and(fetState()->only(array_keys($first)))->toBe($first);
    });

    it('lets one of two concurrent stamps win, the first', function () {
        fetSay('Quiero conocer el asesor', 'wamid.in.1');
        DB::table('conversation_funnel_states')->update(['entry_stamped_at' => null]);
        $states = app(FunnelStates::class);
        $conversation = Conversation::sole();

        // Two deliveries of the same message, each turn stamping the state it created.
        $a = $states->stampEntry($conversation, $this->product, $this->funnel, new FunnelEntry('wamid.in.1', 0, null));
        $b = $states->stampEntry($conversation, $this->product, $this->funnel, new FunnelEntry('wamid.in.1', 3, null));

        expect([$a, $b])->toBe([true, false])
            ->and(fetState()->entry_prior_user_messages)->toBe(0);
    });

    it('does not count a retried message\'s own saved row as an earlier one', function () {
        // A first attempt saved the turn and created the state, then failed before stamping it.
        Conversation::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE, 'last_session_at' => now()]);
        WhatsAppMessage::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE, 'role' => 'user', 'content' => 'Quiero conocer el asesor', 'wamid' => 'wamid.in.5']);
        $states = app(FunnelStates::class);
        $states->forTurn('wamid.in.5');
        $states->save(Conversation::sole(), $this->product, $this->funnel, GuidedFunnel::STAGE);

        ProcessWhatsAppMessage::dispatchSync(store: $this->store->fresh(), from: FET_PHONE, messageBody: 'Quiero conocer el asesor', phoneId: 'wamid.in.5', messageType: 'text', productContext: $this->product->id);

        expect(fetState()->entry_prior_user_messages)->toBe(0)
            ->and(fetState()->entry_message_id)->toBe(WhatsAppMessage::where('wamid', 'wamid.in.5')->orderBy('id')->value('id'));
    });

    it('never stamps a state created by another message turn, even one that failed before stamping it', function () {
        $silent = fetProduct($this->store, 'Sin presentación', null);
        $funnel = app(SalesFunnelVersions::class)->publish($silent, GuidedFunnel::definition('INSTRUCCION', 2));
        // Both messages arrived; the first one's turn created the state and failed before stamping it.
        Conversation::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE, 'last_session_at' => now()]);
        $this->travel(1)->seconds();
        Conversation::sole()->update(['last_session_at' => now()]);
        $this->travel(1)->seconds();
        $states = app(FunnelStates::class);
        $states->forTurn('wamid.primero');
        $states->save(Conversation::sole(), $silent, $funnel, GuidedFunnel::STAGE);

        ProcessWhatsAppMessage::dispatchSync(store: $this->store->fresh(), from: FET_PHONE, messageBody: '¿Cómo funciona?', phoneId: 'wamid.segundo', messageType: 'text', productContext: $silent->id);

        expect(fetState($silent)->entry_stamped_at)->toBeNull()
            ->and(fetState($silent)->entry_wamid)->toBe('wamid.primero');

        // The first message's retry stamps it, with its own message.
        ProcessWhatsAppMessage::dispatchSync(store: $this->store->fresh(), from: FET_PHONE, messageBody: 'Quiero conocer', phoneId: 'wamid.primero', messageType: 'text', productContext: $silent->id);

        expect(fetState($silent)->entry_stamped_at)->not->toBeNull()
            ->and(fetState($silent)->entry_wamid)->toBe('wamid.primero')
            ->and(fetState($silent)->entry_message_id)->toBe(WhatsAppMessage::where('role', 'user')->where('wamid', 'wamid.primero')->value('id'));
    });

    it('leaves a state from before its message arrived unstamped', function () {
        $this->travel(-2)->days();
        Conversation::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE, 'last_session_at' => now()]);
        DB::table('conversation_funnel_states')->insert([
            'conversation_id' => Conversation::sole()->id, 'product_id' => $this->product->id, 'sales_funnel_id' => $this->funnel->id,
            'stage' => GuidedFunnel::STAGE, 'stage_interactions' => 0, 'stage_entered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->travelBack();
        $this->travelTo('2026-11-28 15:00:00');

        fetSay('Hola de nuevo', 'wamid.in.6');

        expect(fetState()->entry_stamped_at)->toBeNull();
    });

    it('stamps nothing in a sales store, whose flow has no funnel', function () {
        fakeExternalApis();
        $sales = makeStore(['conversation_mode' => Store::MODE_SALES]);
        Product::create(['store_id' => $sales->id, 'name' => 'Zapatos', 'description' => 'Cuero', 'price' => 100, 'stock' => 3]);
        Conversation::create(['store_id' => $sales->id, 'customer_phone' => FET_PHONE, 'last_session_at' => now()]);

        ProcessWhatsAppMessage::dispatchSync(store: $sales, from: FET_PHONE, messageBody: 'Hola', phoneId: 'wamid.in.7', messageType: 'text', referral: ['source_id' => '1', 'source_type' => 'ad']);

        expect(ConversationFunnelState::count())->toBe(0);
    });
});

describe('the webhook', function () {
    it('passes Meta\'s referral fields to the job, as they came', function () {
        Queue::fake();
        $payload = ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => $this->store->wa_phone_number_id],
            'messages' => [['from' => FET_PHONE, 'id' => 'wamid.in.8', 'type' => 'text', 'text' => ['body' => 'Hola'],
                'referral' => ['source_id' => '120211', 'source_type' => 'ad', 'ctwa_clid' => 'clid-xyz', 'headline' => 'Titular']]],
        ]]]]]];
        $raw = json_encode($payload);

        $this->call('POST', '/api/whatsapp/webhook/any-token', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'app-secret')], $raw)->assertOk();

        Queue::assertPushed(ProcessWhatsAppMessage::class, fn (ProcessWhatsAppMessage $job) => $job->referral === ['source_id' => '120211', 'source_type' => 'ad', 'ctwa_clid' => 'clid-xyz']);
    });

    it('passes no referral for a message that did not come from an ad', function () {
        Queue::fake();
        $payload = ['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => $this->store->wa_phone_number_id],
            'messages' => [['from' => FET_PHONE, 'id' => 'wamid.in.9', 'type' => 'text', 'text' => ['body' => 'Hola']]],
        ]]]]]];
        $raw = json_encode($payload);

        $this->call('POST', '/api/whatsapp/webhook/any-token', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'app-secret')], $raw)->assertOk();

        Queue::assertPushed(ProcessWhatsAppMessage::class, fn (ProcessWhatsAppMessage $job) => $job->referral === null);
    });
});

describe('the payment version', function () {
    it('keeps the product\'s active version a payment started with, and never changes it', function () {
        $customer = Customer::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE]);
        $payment = Payment::start($customer, Plan::where('product_id', $this->product->id)->sole(), now()->addDays(2));

        // Not mass assignable: an update ignores it; set directly, it is refused.
        $payment->update(['sales_funnel_id' => null]);
        $payment->sales_funnel_id = null;

        expect($payment->fresh()->sales_funnel_id)->toBe($this->funnel->id)
            ->and(fn () => $payment->save())->toThrow(InvalidArgumentException::class);
    });

    it('keeps none for a product without an active funnel', function () {
        app(SalesFunnelVersions::class)->deactivate($this->product);
        $customer = Customer::create(['store_id' => $this->store->id, 'customer_phone' => FET_PHONE]);

        expect(Payment::start($customer, Plan::where('product_id', $this->product->id)->sole(), now()->addDays(2))->fresh()->sales_funnel_id)->toBeNull();
    });
});

describe('the conversion measurement', function () {
    it('reads a stamped entry as recorded, and keeps deducing one without a stamp', function () {
        fetSay('Quiero conocer el asesor', 'wamid.in.1', ['source_id' => '120211', 'source_type' => 'ad']);
        // Its deduction would now see no reply to the turn: ambiguous. The stamp says new.
        WhatsAppMessage::where('role', 'assistant')->delete();
        // A second prospect without a stamp, and without any message: an anomaly by deduction.
        $other = '573004440002';
        $conversation = DB::table('conversations')->insertGetId(['store_id' => $this->store->id, 'customer_phone' => $other, 'last_session_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('conversation_funnel_states')->insert(['conversation_id' => $conversation, 'product_id' => $this->product->id, 'sales_funnel_id' => $this->funnel->id,
            'stage' => GuidedFunnel::STAGE, 'stage_interactions' => 0, 'stage_entered_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $filter = new ConversionFilter($this->store->id, $this->product->id, CarbonImmutable::parse('2026-11-28 00:00:00', 'UTC'), CarbonImmutable::parse('2026-11-29 00:00:00', 'UTC'));
        $prospects = app(ConversionMetrics::class)->prospects($filter)->keyBy('phone');

        expect($prospects[FET_PHONE]->entryType)->toBe(ConversionFilter::ENTRY_NEW)
            ->and($prospects[FET_PHONE]->instrumented)->toBeTrue()
            ->and($prospects[FET_PHONE]->version)->toBe($this->funnel->version)
            ->and($prospects[FET_PHONE]->referralSourceType)->toBe('ad')
            ->and($prospects[FET_PHONE]->referralSourceId)->toBe('120211')
            ->and($prospects[$other]->instrumented)->toBeFalse()
            ->and($prospects[$other]->entryType)->toBe(ConversionFilter::ENTRY_NO_MESSAGE);
    });
});

describe('the three phases together', function () {
    it('follows an ad entry to a confirmed payment, into the dashboard and the comparison', function () {
        fetSay('Quiero conocer el asesor', 'wamid.in.1', ['source_id' => '120211', 'source_type' => 'ad', 'ctwa_clid' => 'clid-1']);

        $customer = Customer::where('store_id', $this->store->id)->where('customer_phone', FET_PHONE)->sole();
        $payment = Payment::start($customer, Plan::where('product_id', $this->product->id)->sole(), now()->addDays(2));
        DB::table('payment_receipts')->insert(['store_id' => $this->store->id, 'payment_id' => $payment->id, 'file_hash' => Str::random(40), 'created_at' => now()->addHour(), 'updated_at' => now()->addHour()]);
        $payment->update(['status' => Payment::STATUS_UNDER_REVIEW, 'receipt_submitted_at' => now()->addHour()]);
        $payment->update(['status' => Payment::STATUS_CONFIRMED, 'reviewed_at' => now()->addHours(2)]);

        $filter = ConversionFilter::forLocalDays($this->store->id, $this->product->id, '2026-11-28', '2026-11-28', 'America/Bogota');
        $report = app(ConversionMetrics::class)->report($filter, CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'));
        $prospect = $report->prospects->sole();

        expect($payment->fresh()->sales_funnel_id)->toBe($this->funnel->id)
            ->and($prospect->instrumented)->toBeTrue()
            ->and($prospect->entryType)->toBe(ConversionFilter::ENTRY_NEW)
            ->and($prospect->referralSourceId)->toBe('120211')
            ->and($prospect->paid())->toBeTrue()
            ->and($report->summary()['conversion_general_pct'])->toBe(100.0)
            ->and($report->summary()['cohorte'])->toBe('completa');

        $comparison = app(\App\Platform\Commerce\ConversionComparison::class)->compare(
            ConversionFilter::forLocalDays($this->store->id, $this->product->id, '2026-11-01', '2026-11-27', 'America/Bogota'),
            $filter,
            CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'),
        );

        expect(collect($comparison['rows'])->firstWhere('key', 'pagos_confirmados_7d')['b'])->toBe(1);
    });
});
