<?php

/*
 * The dashboard's monitoring view: today, yesterday or a range of local
 * days; what has been observed up to now (no window, no wait for a volume),
 * from the bot's first message to the confirmed payment, with the replies,
 * the exposure to the offer, where each prospect stands now and where they
 * came from; one product at a time, never counting a person twice.
 */

use App\Filament\Pages\ConversionDashboard;
use App\Filament\Widgets\Conversion\ConversionJourneyTable;
use App\Filament\Widgets\Conversion\ConversionProspectsTable;
use App\Filament\Widgets\Conversion\ConversionResponsesTable;
use App\Filament\Widgets\Conversion\ConversionStates;
use App\Filament\Widgets\Conversion\ConversionStats;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesFunnel;
use App\Models\Store;
use App\Models\Topic;
use App\Models\User;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Commerce\ConversionProspect;
use App\Platform\Commerce\ConversionReport;
use App\Platform\Funnel\GuidedFunnel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    // 28/11 at 12:00 in Bogotá.
    $this->travelTo('2026-11-28 17:00:00');
    $this->store = makeStore(['conversation_mode' => Store::MODE_KNOWLEDGE, 'alert_phone' => '+57 311 000 0001']);
    Topic::create(['store_id' => $this->store->id, 'key' => 'tema', 'label' => 'Tema', 'instructions' => 'I']);
    $this->product = moProduct('Coach');
    $this->version = moVersion($this->product);
    $this->operator = User::factory()->create(['store_id' => $this->store->id, 'is_super_admin' => false]);
    // Recording began after every entry of these tests unless one says otherwise: older entries are deduced.
    config(['botinker.conversion_metrics.presentation_deduction_cutoff' => '2026-12-01T00:00:00Z']);
});

function moProduct(string $name): Product
{
    return Product::create(['store_id' => test()->store->id, 'domain_key' => 'tema', 'name' => $name, 'description' => 'D', 'price' => 0, 'stock' => 1, 'access_mode' => Product::ACCESS_SUBSCRIPTION]);
}

function moVersion(Product $product): SalesFunnel
{
    return SalesFunnel::create(['product_id' => $product->id, 'version' => 1, 'definition' => GuidedFunnel::definition('INSTRUCCION', 1),
        'product_snapshot' => ['opening_message' => 'Presentación'], 'published_at' => '2026-11-01 00:00:00']);
}

function moMessage(string $phone, string $role, string $at): int
{
    return DB::table('whatsapp_messages')->insertGetId(['store_id' => test()->store->id, 'customer_phone' => $phone, 'role' => $role,
        'content' => $role === 'user' ? 'MENSAJE-CLIENTE' : 'MENSAJE-BOT', 'created_at' => $at, 'updated_at' => $at]);
}

/**
 * A funnel entry at $at: by default the customer's message and the bot's
 * reply in that same second (an older entry whose reply was the opening).
 *
 * @param  array{trigger?: string|null, reply?: string|null, product?: Product, stamp?: array<string, mixed>, offer?: string, opening?: string}  $options
 */
function moEnter(string $phone, string $at, array $options = []): void
{
    $product = $options['product'] ?? test()->product;
    $conversation = DB::table('conversations')->insertGetId(['store_id' => test()->store->id, 'customer_phone' => $phone, 'last_session_at' => $at,
        'offers_shown' => isset($options['offer']) ? json_encode([(string) $product->id => $options['offer']]) : null, 'created_at' => $at, 'updated_at' => $at]);
    $trigger = array_key_exists('trigger', $options) ? $options['trigger'] : $at;
    $reply = array_key_exists('reply', $options) ? $options['reply'] : $at;
    $triggerId = $trigger !== null ? moMessage($phone, 'user', $trigger) : null;

    if ($reply !== null) {
        moMessage($phone, 'assistant', $reply);
    }

    $stamp = isset($options['stamp'])
        ? ['entry_stamped_at' => $at, 'entry_sales_funnel_id' => test()->version->id, 'entry_prior_user_messages' => 0, 'entry_message_id' => $triggerId] + $options['stamp']
        : [];
    $stamp += isset($options['opening']) ? ['opening_sent_at' => $options['opening']] : [];

    DB::table('conversation_funnel_states')->insert(['conversation_id' => $conversation, 'product_id' => $product->id, 'sales_funnel_id' => test()->version->id,
        'stage' => GuidedFunnel::STAGE, 'stage_interactions' => 0, 'stage_entered_at' => $at, 'created_at' => $at, 'updated_at' => $at] + $stamp);
}

function moPayment(string $phone, string $at, string $status, ?string $receipt = null, ?string $reviewed = null): void
{
    $customer = Customer::firstOrCreate(['store_id' => test()->store->id, 'customer_phone' => $phone]);
    $payment = DB::table('payments')->insertGetId(['store_id' => test()->store->id, 'customer_id' => $customer->id, 'product_id' => test()->product->id,
        'plan_name' => 'Mensual', 'amount' => 19900, 'currency' => 'COP', 'duration_days' => 30, 'status' => $status,
        'receipt_submitted_at' => $receipt, 'reviewed_at' => $reviewed, 'created_at' => $at, 'updated_at' => $at]);

    if ($receipt !== null) {
        DB::table('payment_receipts')->insert(['store_id' => test()->store->id, 'payment_id' => $payment, 'file_hash' => Str::random(40), 'created_at' => $receipt, 'updated_at' => $receipt]);
    }
}

/**
 * A: presented (deduced), replied, paid. B: entry recorded from an ad, its
 * presentation recorded, never replied (6 days ago). C: no presentation, the
 * first message answered, the plan list shown, a plan pending. D: today,
 * presented, replied, receipt under review. E: today, presented, silent.
 */
function moJourney(): void
{
    moEnter('573001000001', '2026-11-21 10:00:00');
    moMessage('573001000001', 'user', '2026-11-21 10:02:00');
    moMessage('573001000001', 'user', '2026-11-21 10:03:00');
    moMessage('573001000001', 'user', '2026-11-21 10:04:00');
    moPayment('573001000001', '2026-11-21 10:05:00', 'confirmed', '2026-11-21 10:20:00', '2026-11-21 11:00:00');

    moEnter('573001000002', '2026-11-22 10:00:00', ['stamp' => ['opening_sent_at' => '2026-11-22 10:00:00', 'entry_referral_source_type' => 'ad', 'entry_referral_source_id' => '120000']]);

    moEnter('573001000003', '2026-11-23 10:00:00', ['trigger' => '2026-11-23 09:59:57', 'reply' => '2026-11-23 09:59:59', 'offer' => '2026-11-23T10:06:00+00:00']);
    moMessage('573001000003', 'user', '2026-11-23 10:05:00');
    moPayment('573001000003', '2026-11-23 10:10:00', 'pending');

    moEnter('573001000004', '2026-11-28 15:00:00');
    moMessage('573001000004', 'user', '2026-11-28 15:20:00');
    moPayment('573001000004', '2026-11-28 15:25:00', 'under_review', '2026-11-28 15:30:00');

    moEnter('573001000005', '2026-11-28 16:30:00');

    // Another product's prospect, and conversations that are never prospects of anyone: the alert phone, an internal number.
    moEnter('573001000006', '2026-11-24 10:00:00', ['product' => moProduct('Otro')]);
    DB::table('conversations')->insert(['store_id' => test()->store->id, 'customer_phone' => '573110000001', 'created_at' => '2026-11-24 10:00:00', 'updated_at' => '2026-11-24 10:00:00']);
    DB::table('conversations')->insert(['store_id' => test()->store->id, 'customer_phone' => '573999999999', 'created_at' => '2026-11-24 10:00:00', 'updated_at' => '2026-11-24 10:00:00']);
}

function moFilters(array $overrides = []): array
{
    return array_merge(['product_id' => test()->product->id, 'period' => 'rango', 'from' => '2026-11-20', 'until' => '2026-11-28'], $overrides);
}

function moReport(array $overrides = []): ConversionReport
{
    test()->actingAs(test()->operator);
    config(['botinker.conversion_metrics.internal_phones' => ['573999999999']]);

    return app(ConversionMetrics::class)->report(ConversionDashboard::filter(moFilters($overrides)));
}

describe('the period', function () {
    it('reads today and yesterday as whole local days, and a range by its days', function () {
        // 29/11 at 04:30 UTC is still 28/11 in Bogotá.
        $this->travelTo('2026-11-29 04:30:00');
        $this->actingAs($this->operator);

        $today = ConversionDashboard::filter(moFilters(['period' => 'hoy', 'from' => null, 'until' => null]));
        $yesterday = ConversionDashboard::filter(moFilters(['period' => 'ayer', 'from' => null, 'until' => null]));
        $range = ConversionDashboard::filter(moFilters());

        expect([$today->from->toDateTimeString(), $today->to->toDateTimeString()])->toBe(['2026-11-28 05:00:00', '2026-11-29 05:00:00'])
            ->and([$yesterday->from->toDateTimeString(), $yesterday->to->toDateTimeString()])->toBe(['2026-11-27 05:00:00', '2026-11-28 05:00:00'])
            ->and([$range->from->toDateTimeString(), $range->to->toDateTimeString()])->toBe(['2026-11-20 05:00:00', '2026-11-29 05:00:00'])
            ->and(ConversionDashboard::missingFilter(moFilters(['period' => 'hoy', 'from' => null, 'until' => null])))->toBeNull()
            ->and(ConversionDashboard::missingFilter(moFilters(['until' => null])))->toBe('Falta la fecha «Hasta (incluido)».');
    });

    it('shows today\'s prospects at once, the entry exactly at midnight included and the next midnight not', function () {
        moEnter('573001000010', '2026-11-28 05:00:00');
        moEnter('573001000011', '2026-11-28 16:59:00');
        moEnter('573001000012', '2026-11-29 05:00:00');

        expect(moReport(['period' => 'hoy'])->prospects->pluck('phone')->sort()->values()->all())->toBe(['573001000010', '573001000011'])
            ->and(moReport(['period' => 'ayer'])->prospects)->toHaveCount(0);
    });
});

describe('the observed journey', function () {
    it('counts each stage once per person, with its shares and who did not go on', function () {
        moJourney();

        $journey = collect(moReport()->journey())->keyBy('stage');

        expect($journey->map(fn (array $row) => $row['count'])->all())->toBe([
            'prospectos' => 5, 'mensaje_inicial' => 5, 'respondieron_inicial' => 3, 'presentacion' => 4,
            'respondieron_presentacion' => 2, 'plan' => 3, 'comprobante' => 2, 'pago' => 1,
        ])
            ->and($journey->map(fn (array $row) => $row['lost'])->all())->toBe([
                'prospectos' => null, 'mensaje_inicial' => 0, 'respondieron_inicial' => 2, 'presentacion' => 1,
                'respondieron_presentacion' => 2, 'plan' => 0, 'comprobante' => 1, 'pago' => 1,
            ])
            ->and($journey['respondieron_inicial']['of_total'])->toBe(60.0)
            ->and($journey['respondieron_inicial']['of_previous'])->toBe(60.0)
            ->and($journey['respondieron_inicial']['lost_pct'])->toBe(40.0)
            ->and(moReport()->biggestLoss())->toBe('respondieron_inicial');
    });

    it('measures the replies to the first message and to the presentation, never the bot\'s own messages', function () {
        moJourney();

        $responses = moReport()->responses();

        expect($responses['rows'][0])->toMatchArray(['key' => 'inicial', 'received' => 5, 'replied' => 3, 'not_replied' => 2, 'rate' => 60.0])
            ->and($responses['rows'][1])->toMatchArray(['key' => 'presentacion', 'received' => 4, 'replied' => 2, 'not_replied' => 2, 'rate' => 50.0])
            ->and($responses['replied_without_plan'])->toBe(0)
            ->and(moReport()->group('lost:respondieron_inicial')->pluck('phone')->sort()->values()->all())->toBe(['573001000002', '573001000005']);
    });

    it('records the presentation when it went out and deduces it only for older entries', function () {
        moJourney();

        $prospects = moReport()->prospects->keyBy('phone');

        expect($prospects['573001000002']->presentationAt)->toBe(strtotime('2026-11-22 10:00:00 UTC'))
            ->and($prospects['573001000002']->presentationDeduced)->toBeFalse()
            ->and($prospects['573001000001']->presentationDeduced)->toBeTrue()
            // An entry whose reply is not the opening (two seconds apart): no presentation is assumed.
            ->and($prospects['573001000003']->presentationAt)->toBeNull()
            ->and($prospects['573001000003']->offerShown)->toBeTrue();
    });

    it('rates confirmed payments over those exposed to the offer, the ones in process apart', function () {
        moJourney();

        expect(moReport()->conversion())->toMatchArray([
            'exposed' => 5, 'paid' => 1, 'rate' => 20.0, 'in_process' => 3, 'without_activity' => 1, 'small_sample' => true,
        ]);
    });

    it('tells where each prospect stands now, never taking silence for a loss', function () {
        moJourney();
        $report = moReport();

        expect($report->currentStates())->toBe([
            ConversionProspect::STATE_ACTIVE => 1,
            ConversionProspect::STATE_PAYMENT_PENDING => 1,
            ConversionProspect::STATE_IN_REVIEW => 1,
            ConversionProspect::STATE_PAID => 1,
            ConversionProspect::STATE_INACTIVE => 1,
        ])
            ->and($report->group('state:'.ConversionProspect::STATE_INACTIVE)->pluck('phone')->all())->toBe(['573001000002'])
            ->and($report->group('state:'.ConversionProspect::STATE_ACTIVE)->pluck('phone')->all())->toBe(['573001000005']);

        // The threshold only names the state: with 7 days, B is still advancing.
        config(['botinker.conversion_metrics.inactive_after_hours' => 168]);

        expect(moReport()->currentStates()[ConversionProspect::STATE_ACTIVE])->toBe(2);
    });

    it('keeps acquisition to what is known: the store\'s conversations and Meta\'s referral', function () {
        moJourney();

        expect(moReport()->acquisition())->toMatchArray([
            // Six customers of the store started a conversation; the alert phone and the internal number do not count.
            'conversations' => 6, 'prospects' => 5, 'from_ads' => 1, 'from_posts' => 0, 'without_referral' => 0, 'not_instrumented' => 4,
            'top_ads' => ['120000' => 1],
        ]);
    });

    it('follows the days of a range and keeps a single day as one', function () {
        moJourney();

        $days = collect(moReport()->daily('America/Bogota'))->keyBy('key');

        expect($days)->toHaveCount(9)
            ->and($days['2026-11-21'])->toMatchArray(['prospects' => 1, 'exposed' => 1, 'paid' => 1, 'conversion' => 100.0])
            ->and($days['2026-11-28'])->toMatchArray(['prospects' => 2, 'exposed' => 2, 'plans' => 1, 'receipts' => 1, 'paid' => 0, 'conversion' => 0.0])
            ->and(moReport(['period' => 'hoy'])->daily('America/Bogota'))->toHaveCount(1);
    });
});

describe('the presentation cutoff and the first message', function () {
    beforeEach(function () {
        config(['botinker.conversion_metrics.presentation_deduction_cutoff' => '2026-11-25T00:00:00Z']);
    });

    it('deduces a presentation only before the cutoff and takes a recorded one at any time', function () {
        // Before the cutoff: no record (deduced), a record. After it: a record, no record. An old entry presented after it.
        moEnter('573002000001', '2026-11-21 10:00:00');
        moEnter('573002000002', '2026-11-21 11:00:00', ['opening' => '2026-11-21 11:00:00']);
        moEnter('573002000003', '2026-11-26 10:00:00', ['opening' => '2026-11-26 10:00:00']);
        moEnter('573002000004', '2026-11-26 11:00:00');
        moEnter('573002000005', '2026-11-22 10:00:00', ['trigger' => '2026-11-22 09:59:57', 'reply' => '2026-11-22 09:59:59', 'opening' => '2026-11-26 12:00:00']);

        $p = moReport()->prospects->keyBy('phone');
        $state = fn (string $phone) => [$p[$phone]->presentationAt, $p[$phone]->presentationDeduced];

        expect($state('573002000001'))->toBe([strtotime('2026-11-21 10:00:00 UTC'), true])
            ->and($state('573002000002'))->toBe([strtotime('2026-11-21 11:00:00 UTC'), false])
            ->and($state('573002000003'))->toBe([strtotime('2026-11-26 10:00:00 UTC'), false])
            // The same quick reply that is deduced before the cutoff is no presentation after it.
            ->and($state('573002000004'))->toBe([null, false])
            ->and($p['573002000004']->exposed())->toBeFalse()
            ->and($state('573002000005'))->toBe([strtotime('2026-11-26 12:00:00 UTC'), false]);
    });

    it('deduces nothing without a cutoff, and keeps every recorded presentation', function () {
        config(['botinker.conversion_metrics.presentation_deduction_cutoff' => null]);
        moEnter('573002000001', '2026-11-21 10:00:00');
        moEnter('573002000002', '2026-11-21 11:00:00', ['opening' => '2026-11-21 11:00:00']);

        $p = moReport()->prospects->keyBy('phone');

        expect($p['573002000001']->presentationAt)->toBeNull()
            ->and($p['573002000002']->presentationAt)->toBe(strtotime('2026-11-21 11:00:00 UTC'));
    });

    it('never takes an earlier conversation\'s reply for the first message of a deduced entry', function () {
        // An earlier conversation, then an entry whose state came before its messages were saved.
        moMessage('573002000001', 'user', '2026-11-20 09:00:00');
        moMessage('573002000001', 'assistant', '2026-11-20 09:00:01');
        moEnter('573002000001', '2026-11-21 10:00:00', ['trigger' => null, 'reply' => null]);
        moMessage('573002000001', 'user', '2026-11-21 10:00:01');
        moMessage('573002000001', 'assistant', '2026-11-21 10:00:05');

        $p = moReport()->prospects->firstWhere('phone', '573002000001');

        expect($p->initialAt)->toBe(strtotime('2026-11-21 10:00:05 UTC'))
            // Its own entry message came before that first message: no reply to it yet.
            ->and($p->repliedInitial)->toBeFalse();
    });

    it('accepts a deduced first message up to 2 seconds before the entry, not 3', function () {
        moEnter('573002000001', '2026-11-21 10:00:00', ['trigger' => '2026-11-21 09:59:58', 'reply' => '2026-11-21 09:59:58']);
        moEnter('573002000002', '2026-11-21 11:00:00', ['trigger' => '2026-11-21 10:59:57', 'reply' => '2026-11-21 10:59:57']);

        $p = moReport()->prospects->keyBy('phone');

        expect($p['573002000001']->initialAt)->toBe(strtotime('2026-11-21 09:59:58 UTC'))
            ->and($p['573002000002']->initialAt)->toBeNull();
    });

    it('keeps the first message after a recorded entry message, however long before the entry', function () {
        moEnter('573002000001', '2026-11-21 10:00:00', ['trigger' => '2026-11-21 09:59:50', 'reply' => '2026-11-21 09:59:51', 'stamp' => []]);

        expect(moReport()->prospects->firstWhere('phone', '573002000001')->initialAt)->toBe(strtotime('2026-11-21 09:59:51 UTC'));
    });

    it('splits the presentations into recorded and deduced, adding up to the total', function () {
        config(['botinker.conversion_metrics.presentation_deduction_cutoff' => '2026-12-01T00:00:00Z']);
        moJourney();
        $report = moReport();
        $journey = collect($report->journey())->keyBy('stage');
        $presentation = $report->responses()['rows'][1];

        // B was recorded; A, D and E deduced; C got none.
        expect($journey['presentacion'])->toMatchArray(['count' => 4, 'recorded' => 1, 'deduced' => 3])
            ->and($journey['plan'])->toMatchArray(['recorded' => null, 'deduced' => null])
            ->and($presentation)->toMatchArray(['received' => 4, 'recorded' => 1, 'deduced' => 3])
            ->and($report->responses()['rows'][0])->toMatchArray(['recorded' => null, 'deduced' => null]);

        $this->actingAs($this->operator);

        Livewire::test(ConversionJourneyTable::class, ['pageFilters' => moFilters()])->assertSee('Registradas 1 · deducidas 3');
        Livewire::test(ConversionResponsesTable::class, ['pageFilters' => moFilters()])->assertSee('Registradas 1 · deducidas 3');
    });
});

describe('the dashboard', function () {
    it('shows the indicators with the time of the measurement, the clicks it cannot know and the small sample', function () {
        moJourney();
        $this->actingAs($this->operator);

        Livewire::test(ConversionStats::class, ['pageFilters' => moFilters()])
            ->assertSee('Actualizado a las 12:00:00')
            ->assertSee('No disponible')
            ->assertSee('Expuestos a la oferta')
            ->assertSee('20,00 %')
            ->assertSee('muestra pequeña');
    });

    it('marks the biggest loss and sends its people to the prospect list, each with the conversation', function () {
        moJourney();
        $this->actingAs($this->operator);

        Livewire::test(ConversionJourneyTable::class, ['pageFilters' => moFilters()])
            ->assertSee('La mayor pérdida está antes de «Respondieron al mensaje inicial»')
            ->callAction(TestAction::make('lost')->table('respondieron_inicial'))
            ->assertDispatched('conversion-group', group: 'lost:respondieron_inicial');

        Livewire::test(ConversionProspectsTable::class, ['pageFilters' => moFilters()])
            ->call('showGroup', 'lost:respondieron_inicial')
            ->assertSee('573001000002')
            ->assertSee('573001000005')
            ->assertDontSee('573001000001')
            ->assertSee('Anuncio 120000')
            ->mountAction(TestAction::make('conversation')->table('573001000002'))
            ->assertMountedActionModalSee('MENSAJE-BOT');
    });

    it('opens the replies and the states the same way', function () {
        moJourney();
        $this->actingAs($this->operator);

        Livewire::test(ConversionResponsesTable::class, ['pageFilters' => moFilters()])
            ->assertSee('Presentación comercial')
            ->callAction(TestAction::make('notReplied')->table('presentacion'))
            ->assertDispatched('conversion-group', group: 'lost:respondieron_presentacion');

        Livewire::test(ConversionStates::class, ['pageFilters' => moFilters()])
            ->assertSee('Sin actividad reciente')
            ->callAction(TestAction::make('show')->table(ConversionProspect::STATE_INACTIVE))
            ->assertDispatched('conversion-group', group: 'state:'.ConversionProspect::STATE_INACTIVE);
    });

    it('measures again on «Actualizar»', function () {
        moJourney();
        $this->actingAs($this->operator);
        $filter = ConversionDashboard::filter(moFilters());
        app(ConversionMetrics::class)->cachedReport($filter);

        expect(Cache::has($filter->cacheKey()))->toBeTrue();

        Livewire::test(ConversionDashboard::class, ['filters' => moFilters()])
            ->callAction('refresh')
            ->assertDispatched('conversion-refresh');

        expect(Cache::has($filter->cacheKey()))->toBeFalse();
    });
});

describe('the prospect list and the «Ver» of the other widgets', function () {
    it('is loaded with the page, so a «Ver» never reaches it before it is built', function () {
        expect(ConversionProspectsTable::isLazy())->toBeFalse();
    });

    it('takes a group that arrives before its table is built, without failing', function () {
        // As in production: the event reached a list whose table was not built yet.
        $list = new ConversionProspectsTable;
        $list->showGroup('lost:respondieron_inicial');

        expect($list->group)->toBe('lost:respondieron_inicial');
    });
});

describe('the presentation stage', function () {
    it('is measured against the first message, never against the replies to it', function () {
        moJourney();
        // Got the first message, never wrote back and got no presentation (its reply was not the opening).
        moEnter('573001000007', '2026-11-25 10:00:00', ['trigger' => '2026-11-25 09:59:57', 'reply' => '2026-11-25 09:59:59']);

        $report = moReport();
        $presentation = collect($report->journey())->firstWhere('stage', 'presentacion');

        // 4 of the 6 who got the first message; 3 replied to it, so against them it read 133,33 %.
        expect($presentation)->toMatchArray(['count' => 4, 'of_previous' => 66.67, 'lost' => 2, 'lost_pct' => 33.33, 'base' => 'Recibieron el mensaje inicial'])
            // Whoever got the first message and no presentation, whether or not they replied to it.
            ->and($report->group('lost:presentacion')->pluck('phone')->sort()->values()->all())->toBe(['573001000003', '573001000007']);
    });

    it('keeps every other stage measured against the one listed before it', function () {
        moJourney();

        $journey = collect(moReport()->journey())->keyBy('stage');

        expect($journey->map(fn (array $row) => $row['base'])->filter()->all())->toBe(['presentacion' => 'Recibieron el mensaje inicial'])
            ->and($journey['respondieron_presentacion']['of_previous'])->toBe(50.0)
            ->and($journey['respondieron_inicial']['of_previous'])->toBe(60.0);
    });

    it('says in the table which stage the presentation is measured against', function () {
        moJourney();
        $this->actingAs($this->operator);

        Livewire::test(ConversionJourneyTable::class, ['pageFilters' => moFilters()])
            ->assertSee('De «Recibieron el mensaje inicial»')
            ->assertSee('80,00 %');
    });
});
