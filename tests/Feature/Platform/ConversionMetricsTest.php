<?php

/*
 * ConversionMetrics reproduces the validated read-only conversion query.
 * Every expected number below follows that query's definitions, by hand:
 * one prospect per store + phone digits + product (first entry of the
 * period), the alert phone and internal numbers left out, the version active
 * at the entry, the entry type rules (T, A, 2 s / 1 s, ties), the first
 * receipt from payment_receipts, the 7 / 9 / 30 day windows and the
 * MariaDB rounding of the rates.
 */

use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesFunnel;
use App\Models\Store;
use App\Models\Topic;
use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionProspect;
use App\Platform\Commerce\ConversionReport;
use App\Platform\Funnel\GuidedFunnel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const CM_FROM = '2026-11-10 05:00:00';   // 10/11 00:00 Bogotá

const CM_TO = '2026-11-24 05:00:00';     // 24/11 00:00 Bogotá

beforeEach(function () {
    $this->store = makeStore(['conversation_mode' => Store::MODE_KNOWLEDGE, 'alert_phone' => '+57 311 000 0001']);
    $this->product = cmProduct($this->store, 'Producto A');

    // v1 with an opening; v2 with another opening, published at 15/11 12:00:00; v3 whose opening is the JSON text "null".
    $this->v1 = cmVersion($this->product, '2026-11-01 00:00:00', 'Presentación A');
    $this->v2 = cmVersion($this->product, '2026-11-15 12:00:00', 'Presentación B');
    $this->v3 = cmVersion($this->product, '2026-11-20 00:00:00', 'null');
});

function cmProduct(Store $store, string $name): Product
{
    Topic::firstOrCreate(['store_id' => $store->id, 'key' => 'tema'], ['label' => 'Tema', 'instructions' => 'INSTRUCCIONES']);

    return Product::create([
        'store_id' => $store->id, 'domain_key' => 'tema', 'name' => $name, 'description' => 'D', 'price' => 0, 'stock' => 1,
        'access_mode' => Product::ACCESS_SUBSCRIPTION,
    ]);
}

function cmVersion(Product $product, string $publishedAt, ?string $opening): SalesFunnel
{
    return SalesFunnel::create([
        'product_id' => $product->id,
        'version' => (int) SalesFunnel::where('product_id', $product->id)->max('version') + 1,
        'definition' => GuidedFunnel::definition('INSTRUCCION', 1),
        'product_snapshot' => ['opening_message' => $opening],
        'published_at' => $publishedAt,
    ]);
}

function cmMessage(Store $store, string $phone, string $role, string $at): int
{
    return DB::table('whatsapp_messages')->insertGetId([
        'store_id' => $store->id, 'customer_phone' => $phone, 'role' => $role, 'content' => $role === 'user' ? 'Hola' : 'Respuesta',
        'created_at' => $at, 'updated_at' => $at,
    ]);
}

/**
 * A funnel entry: the conversation, its state at $at and, by default, the
 * turn that made it (the user's message and the reply, in that second).
 *
 * @param  array{trigger?: string|null, reply?: string|null, product?: Product, store?: Store, version?: SalesFunnel}  $options
 */
function cmEnter(string $phone, string $at, array $options = []): void
{
    $store = $options['store'] ?? test()->store;
    $product = $options['product'] ?? test()->product;
    $conversation = DB::table('conversations')->where('store_id', $store->id)->where('customer_phone', $phone)->value('id')
        ?? DB::table('conversations')->insertGetId(['store_id' => $store->id, 'customer_phone' => $phone, 'last_session_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

    $trigger = array_key_exists('trigger', $options) ? $options['trigger'] : $at;
    $reply = array_key_exists('reply', $options) ? $options['reply'] : $at;

    if ($trigger !== null) {
        cmMessage($store, $phone, 'user', $trigger);
    }

    if ($reply !== null) {
        cmMessage($store, $phone, 'assistant', $reply);
    }

    DB::table('conversation_funnel_states')->insert([
        'conversation_id' => $conversation, 'product_id' => $product->id,
        'sales_funnel_id' => ($options['version'] ?? test()->v3)->id, // moves with every save: never the entry's version
        'stage' => GuidedFunnel::STAGE, 'stage_interactions' => 0, 'stage_entered_at' => $at, 'created_at' => $at, 'updated_at' => $at,
    ]);
}

/**
 * A payment with its receipts. receipt_submitted_at is set to a later time
 * on purpose: it is overwritten by every receipt, the first one counts.
 *
 * @param  list<string>  $receipts
 */
function cmPayment(string $phone, string $createdAt, string $status, array $receipts = [], ?string $reviewedAt = null, ?Product $product = null): void
{
    $store = test()->store;
    $product ??= test()->product;
    $customer = Customer::firstOrCreate(['store_id' => $store->id, 'customer_phone' => $phone]);

    $payment = DB::table('payments')->insertGetId([
        'store_id' => $store->id, 'customer_id' => $customer->id, 'product_id' => $product->id, 'plan_name' => 'Mensual',
        'amount' => 19900, 'currency' => 'COP', 'duration_days' => 30, 'status' => $status,
        'receipt_submitted_at' => $receipts === [] ? null : '2026-12-31 00:00:00', 'reviewed_at' => $reviewedAt,
        'created_at' => $createdAt, 'updated_at' => $createdAt,
    ]);

    foreach ($receipts as $at) {
        DB::table('payment_receipts')->insert(['store_id' => $store->id, 'payment_id' => $payment, 'file_hash' => Str::random(40), 'created_at' => $at, 'updated_at' => $at]);
    }
}

/** The cohort of the validated query, measured on 04/12. */
function cmReport(array $overrides = [], string $now = '2026-12-04 12:00:00'): ConversionReport
{
    $filter = new ConversionFilter(
        storeId: test()->store->id,
        productId: test()->product->id,
        from: CarbonImmutable::parse(CM_FROM, 'UTC'),
        to: CarbonImmutable::parse(CM_TO, 'UTC'),
        version: $overrides['version'] ?? null,
        entryType: $overrides['entryType'] ?? null,
        internalPhones: $overrides['internal'] ?? ['573999999999'],
    );

    return app(ConversionMetrics::class)->report($filter, CarbonImmutable::parse($now, 'UTC'));
}

/** The fixture: 18 prospects, each one a rule of the query. */
function cmCohort(): void
{
    // P16: entry exactly at the period's start: included, new.
    cmEnter('573000000016', '2026-11-10 05:00:00');
    // P1: new; confirmed (first receipt at 12/11, the payment's receipt_submitted_at says 31/12); she replied.
    cmEnter('573000000001', '2026-11-11 10:00:00');
    cmMessage(test()->store, '573000000001', 'user', '2026-11-11 10:03:00');
    cmPayment('573000000001', '2026-11-11 10:05:00', 'confirmed', ['2026-11-12 09:00:00', '2026-11-25 09:00:00'], '2026-11-13 09:00:00');
    // P2: previous contact (wrote on 05/11); receipt on day 8, confirmed before day 9: 7-9 days.
    cmMessage(test()->store, '573000000002', 'user', '2026-11-05 10:00:00');
    cmEnter('573000000002', '2026-11-12 10:00:00');
    cmPayment('573000000002', '2026-11-12 10:05:00', 'confirmed', ['2026-11-20 10:00:00'], '2026-11-20 11:00:00');
    // P3: one person written two ways (two conversations): its first entry counts; confirmed on day 10: after 9 days.
    cmEnter('+57 300 000 0003', '2026-11-13 10:00:00');
    cmEnter('573000000003', '2026-11-14 10:00:00');
    cmPayment('+57 300 000 0003', '2026-11-13 10:05:00', 'confirmed', ['2026-11-14 09:00:00'], '2026-11-23 10:00:00');
    // P4: under review, with an earlier payment replaced by another plan: two payments within 9 days.
    cmEnter('573000000004', '2026-11-13 11:00:00');
    cmPayment('573000000004', '2026-11-13 11:05:00', 'expired');
    cmPayment('573000000004', '2026-11-13 11:06:00', 'under_review', ['2026-11-14 11:00:00']);
    // P5: not reflected. P6: rejected. P7: a plan, no receipt.
    cmEnter('573000000005', '2026-11-13 12:00:00');
    cmPayment('573000000005', '2026-11-13 12:05:00', 'not_reflected', ['2026-11-14 12:00:00'], '2026-11-15 12:00:00');
    cmEnter('573000000006', '2026-11-14 09:00:00');
    cmPayment('573000000006', '2026-11-14 09:05:00', 'rejected', ['2026-11-15 09:00:00'], '2026-11-16 09:00:00');
    cmEnter('573000000007', '2026-11-14 11:00:00');
    cmPayment('573000000007', '2026-11-14 11:05:00', 'pending');
    // P8: never answered. P9: answered; a payment created before the entry does not count.
    cmEnter('573000000008', '2026-11-14 12:00:00');
    cmPayment('573000000009', '2026-11-14 09:00:00', 'confirmed', ['2026-11-15 10:00:00'], '2026-11-15 11:00:00');
    cmEnter('573000000009', '2026-11-15 09:00:00');
    cmMessage(test()->store, '573000000009', 'user', '2026-11-15 09:10:00');
    // Ambiguous: P10 the reply 2 s after the trigger; P11 the turn 5 s before the entry; P12 the reply after the entry.
    cmEnter('573000000010', '2026-11-15 10:00:00', ['trigger' => '2026-11-15 09:59:57', 'reply' => '2026-11-15 09:59:59']);
    cmEnter('573000000011', '2026-11-15 11:00:00', ['trigger' => '2026-11-15 10:59:55', 'reply' => '2026-11-15 10:59:55']);
    cmEnter('573000000012', '2026-11-16 09:00:00', ['reply' => '2026-11-16 09:00:01']);
    // P13: no message at all: an anomaly. P14: entered in the very second v2 was published: a tie.
    cmEnter('573000000013', '2026-11-16 10:00:00', ['trigger' => null, 'reply' => null]);
    cmEnter('573000000014', '2026-11-15 12:00:00');
    // P17: confirmed exactly at day 9: after 9 days. P18: confirmed after the 30-day horizon: none.
    cmEnter('573000000017', '2026-11-17 10:00:00');
    cmPayment('573000000017', '2026-11-17 10:05:00', 'confirmed', ['2026-11-18 10:00:00'], '2026-11-26 10:00:00');
    cmEnter('573000000018', '2026-11-18 10:00:00');
    cmPayment('573000000018', '2026-11-18 10:05:00', 'confirmed', ['2026-11-19 10:00:00'], '2026-12-19 10:00:00');
    // P15: under v3, whose opening is the text "null": ambiguous.
    cmEnter('573000000015', '2026-11-21 10:00:00');

    // Never prospects: the alert phone, an internal number, the period's end, before its start, another product, another store.
    cmEnter('573110000001', '2026-11-12 10:00:00');
    cmEnter('573999999999', '2026-11-12 10:00:00');
    cmEnter('573000000020', '2026-11-24 05:00:00');
    cmEnter('573000000021', '2026-11-09 10:00:00');
    $other = cmProduct(test()->store, 'Producto B');
    cmEnter('573000000022', '2026-11-12 10:00:00', ['product' => $other]);
    $otherStore = makeStore();
    cmEnter('573000000023', '2026-11-12 10:00:00', ['store' => $otherStore, 'product' => cmProduct($otherStore, 'Producto C')]);
}

it('reproduces every column of the validated query', function () {
    cmCohort();

    expect(cmReport()->summary())->toBe([
        'cohorte' => 'completa',
        'prospectos' => 18,
        'prospectos_nuevos' => 11,
        'prospectos_contacto_previo' => 1,
        'entradas_ambiguas' => 5,
        'anomalias_sin_mensaje' => 1,
        'personas_con_varias_entradas' => 1,
        'eligieron_plan_7d' => 9,
        'enviaron_comprobante_7d' => 7,
        'pagos_confirmados_7d' => 1,
        'conversion_general_pct' => 5.56,
        'pagos_confirmados_7d_nuevos' => 1,
        'conversion_nuevos_pct' => 9.09,
        'pagos_confirmados_7d_contacto_previo' => 0,
        'conversion_contacto_previo_pct' => 0.0,
        'principal_confirmado_comprobante_7_9d' => 1,
        'principal_confirmado_posterior_9d' => 2,
        'principal_en_revision' => 1,
        'principal_no_reflejado' => 1,
        'principal_rechazado' => 1,
        'principal_sin_pago_confirmado' => 11,
        'con_pago_confirmado_hasta_9d' => 2,
        'con_pago_confirmado_posterior_9d' => 2,
        'con_pago_en_revision' => 1,
        'con_pago_no_reflejado' => 1,
        'con_pago_rechazado' => 1,
        'personas_con_varios_pagos_9d' => 1,
    ]);
});

it('classifies each entry as the query does', function () {
    cmCohort();

    $types = cmReport()->prospects->mapWithKeys(fn (ConversionProspect $p) => [$p->phone => $p->entryType]);

    expect($types['573000000002'])->toBe(ConversionFilter::ENTRY_PREVIOUS_CONTACT)
        ->and($types['573000000003'])->toBe(ConversionFilter::ENTRY_NEW)
        ->and($types['573000000010'])->toBe(ConversionFilter::ENTRY_AMBIGUOUS)
        ->and($types['573000000011'])->toBe(ConversionFilter::ENTRY_AMBIGUOUS)
        ->and($types['573000000012'])->toBe(ConversionFilter::ENTRY_AMBIGUOUS)
        ->and($types['573000000013'])->toBe(ConversionFilter::ENTRY_NO_MESSAGE)
        ->and($types['573000000014'])->toBe(ConversionFilter::ENTRY_AMBIGUOUS)
        ->and($types['573000000015'])->toBe(ConversionFilter::ENTRY_AMBIGUOUS)
        ->and($types['573000000016'])->toBe(ConversionFilter::ENTRY_NEW);
});

it('takes the version active at the entry, not the state\'s current one', function () {
    cmCohort();

    $versions = cmReport()->prospects->countBy('version')->sortKeys()->all();

    expect($versions)->toBe([1 => 12, 2 => 5, 3 => 1])
        ->and(cmReport(['version' => 1])->summary()['prospectos'])->toBe(12)
        ->and(cmReport(['entryType' => ConversionFilter::ENTRY_NEW])->summary()['prospectos'])->toBe(11);
});

it('counts the first entry once, with the person written in two ways', function () {
    cmCohort();

    $person = cmReport()->prospects->firstWhere('phone', '573000000003');

    expect($person->entriesInPeriod)->toBe(2)
        ->and($person->enteredAt->toDateTimeString())->toBe('2026-11-13 10:00:00')
        ->and($person->status())->toBe(ConversionProspect::PAID_AFTER_9D);
});

it('leaves internal numbers out only when they are listed', function () {
    cmCohort();

    expect(cmReport(['internal' => []])->summary()['prospectos'])->toBe(19);
});

it('marks the cohort incomplete until its 9 days are over', function () {
    cmCohort();

    expect(cmReport([], '2026-12-03 04:59:59')->summary()['cohorte'])->toBe('INCOMPLETA: no usar')
        ->and(cmReport([], '2026-12-03 05:00:00')->summary()['cohorte'])->toBe('completa');
});

it('builds the funnel by stage', function () {
    cmCohort();

    expect(cmReport()->funnel())->toBe([
        ['stage' => 'prospectos', 'label' => 'Prospectos', 'count' => 18, 'of_previous' => null, 'of_prospects' => 100.0],
        // P1 and P9 wrote after their entry; so did P3, from its second conversation.
        ['stage' => 'respondieron', 'label' => 'Respondieron', 'count' => 3, 'of_previous' => 16.67, 'of_prospects' => 16.67],
        ['stage' => 'eligieron_plan_7d', 'label' => 'Eligieron plan', 'count' => 9, 'of_previous' => 300.0, 'of_prospects' => 50.0],
        ['stage' => 'enviaron_comprobante_7d', 'label' => 'Enviaron comprobante', 'count' => 7, 'of_previous' => 77.78, 'of_prospects' => 38.89],
        ['stage' => 'pagos_confirmados_7d', 'label' => 'Pago confirmado', 'count' => 1, 'of_previous' => 14.29, 'of_prospects' => 5.56],
    ]);
});

it('groups the entries by local day and in blocks of three days, with their maturity', function () {
    cmCohort();

    $daily = collect(cmReport()->daily('America/Bogota'))->keyBy('key');
    $blocks = cmReport([], '2026-11-25 12:00:00')->blocks('America/Bogota');

    expect($daily)->toHaveCount(14)
        ->and($daily['2026-11-13']['prospects'])->toBe(3)
        ->and($daily['2026-11-11']['conversion'])->toBe(100.0)
        // Bogotá days (UTC-5): 10-12/11, 13-15/11, 16-18/11, 19-21/11, 22-23/11.
        ->and(array_column($blocks, 'prospects'))->toBe([3, 10, 4, 1, 0])
        ->and(array_column($blocks, 'mature'))->toBe([true, true, false, false, false])
        ->and(array_column($blocks, 'conversion'))->toBe([33.33, 0.0, null, null, null])
        ->and($blocks[4]['from'])->toBe('2026-11-22')
        ->and($blocks[4]['to'])->toBe('2026-11-23');
});

it('lists the prospects lost at each stage', function () {
    cmCohort();

    $lost = fn (string $loss) => cmReport()->lostAt($loss)->pluck('phone')->sort()->values()->all();

    expect($lost(ConversionReport::LOSS_NO_PLAN))->toBe(['573000000009'])
        ->and($lost(ConversionReport::LOSS_NO_RECEIPT))->toBe(['573000000002', '573000000007'])
        ->and($lost(ConversionReport::LOSS_NOT_CONFIRMED))->toBe(['573000000003', '573000000004', '573000000005', '573000000006', '573000000017', '573000000018']);
});

it('caches the measurement as plain values and gives the same prospects back', function () {
    cmCohort();
    $filter = cmReport()->filter;

    $cached = app(ConversionMetrics::class)->cachedReport($filter);

    expect(Cache::get($filter->cacheKey())[0])->toBeArray()
        ->and($cached->prospects->map->toArray()->all())->toBe(app(ConversionMetrics::class)->prospects($filter)->map->toArray()->all());
});

it('rounds the rates as MariaDB does', function () {
    expect(ConversionReport::rate(1, 370))->toBe(0.27)
        ->and(ConversionReport::rate(1, 18))->toBe(5.56)
        ->and(ConversionReport::rate(0, 0))->toBeNull();
});

it('prints the same columns from the command line, read only', function () {
    cmCohort();
    config(['botinker.conversion_metrics.internal_phones' => ['573999999999']]);
    $this->travelTo('2026-12-04 12:00:00');

    $this->artisan('botinker:conversion', ['--store' => $this->store->id, '--product' => $this->product->id, '--from' => '2026-11-10', '--until' => '2026-11-23'])
        ->expectsOutputToContain('Entries from 2026-11-10 05:00:00 to 2026-11-24 05:00:00 UTC')
        ->expectsTable(['column', 'value'], collect(cmReport()->summary())->map(fn ($v, $k) => [$k, $v ?? 'NULL'])->values()->all())
        ->assertSuccessful();

    $this->artisan('botinker:conversion', ['--store' => $this->store->id])->assertExitCode(2);
});

it('reads no message after the period plus 7 days nor payment after the period plus 30', function () {
    cmCohort();
    $before = cmReport()->summary();

    // Later activity of the same people: messages and a renewal well after their windows.
    cmMessage(test()->store, '573000000008', 'user', '2026-12-01 05:00:00');
    cmMessage(test()->store, '573000000009', 'user', '2026-12-20 10:00:00');
    cmPayment('573000000008', '2026-12-24 05:00:00', 'confirmed', ['2026-12-24 06:00:00'], '2026-12-24 07:00:00');
    cmPayment('573000000007', '2026-12-30 10:00:00', 'confirmed', ['2026-12-30 11:00:00'], '2026-12-30 12:00:00');

    DB::enableQueryLog();
    $after = cmReport([], '2027-01-15 12:00:00')->summary();
    $queries = collect(DB::getQueryLog());

    $messages = $queries->first(fn (array $q) => str_contains($q['query'], 'whatsapp_messages') && str_contains($q['query'], 'created_at') && str_contains($q['query'], '<'));
    $payments = $queries->first(fn (array $q) => str_contains($q['query'], 'from "payments"'));

    expect(array_diff_key($after, ['cohorte' => true]))->toBe(array_diff_key($before, ['cohorte' => true]))
        ->and(collect($messages['bindings'])->map(fn ($b) => (string) $b)->all())->toContain('2026-12-01 05:00:00')
        ->and(collect($payments['bindings'])->map(fn ($b) => (string) $b)->all())->toContain('2026-11-10 05:00:00')
        ->and(collect($payments['bindings'])->map(fn ($b) => (string) $b)->all())->toContain('2026-12-24 05:00:00');
});
