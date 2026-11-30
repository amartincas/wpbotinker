<?php

/*
 * Phase 2: commercial experiments and comparisons. An experiment records
 * a change and when it was published; the baseline and the experiment
 * cohorts of each product are measured as the dashboard measures one, side
 * by side, and exported with masked phones. Nothing is decided by the system.
 */

use App\Filament\Pages\ConversionComparisonPage;
use App\Filament\Pages\ConversionDashboard;
use App\Filament\Resources\CommercialExperiments\Pages\CreateCommercialExperiment;
use App\Filament\Resources\CommercialExperiments\Pages\EditCommercialExperiment;
use App\Filament\Resources\CommercialExperiments\Pages\ListCommercialExperiments;
use App\Filament\Widgets\Conversion\ConversionComparisonTable;
use App\Models\CommercialExperiment;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesFunnel;
use App\Models\Store;
use App\Models\Topic;
use App\Models\User;
use App\Platform\Commerce\ConversionComparison;
use App\Platform\Commerce\ConversionCsv;
use App\Platform\Commerce\ConversionExperiments;
use App\Platform\Commerce\ConversionFilter;
use App\Platform\Commerce\ConversionMetrics;
use App\Platform\Funnel\GuidedFunnel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-30 12:00:00');
    $this->store = makeStore(['conversation_mode' => Store::MODE_KNOWLEDGE]);
    $this->product = ceProduct($this->store, 'Coach');
    $this->operator = User::factory()->create(['store_id' => $this->store->id, 'is_super_admin' => false]);

    // Baseline 10-24/11: 2 prospects, 1 paid. Experiment from 03/12: 3 prospects, 2 paid.
    ceEnter('573005550001', '2026-11-11 10:00:00', paid: true);
    ceEnter('573005550002', '2026-11-12 10:00:00');
    ceEnter('573005550003', '2026-12-04 10:00:00', paid: true);
    ceEnter('573005550004', '2026-12-05 10:00:00', paid: true);
    ceEnter('573005550005', '2026-12-06 10:00:00');
});

function ceProduct(Store $store, string $name, bool $guided = true): Product
{
    Topic::firstOrCreate(['store_id' => $store->id, 'key' => 'tema'], ['label' => 'Tema', 'instructions' => 'I']);
    $product = Product::create(['store_id' => $store->id, 'domain_key' => 'tema', 'name' => $name, 'description' => 'D', 'price' => 0, 'stock' => 1, 'access_mode' => Product::ACCESS_SUBSCRIPTION]);
    SalesFunnel::create(['product_id' => $product->id, 'version' => 1, 'product_snapshot' => ['opening_message' => 'Presentación'], 'published_at' => '2026-11-01 00:00:00',
        'definition' => $guided ? GuidedFunnel::definition('I', 1) : ['name' => 'N', 'goal' => 'G', 'stages' => [['key' => 'a', 'type' => 'ai', 'goal' => 'g', 'instructions' => 'i']]]]);

    return $product;
}

/** An entry with its turn; a plan chosen and, if paid, a receipt and its confirmation. */
function ceEnter(string $phone, string $at, bool $paid = false, ?Store $store = null, ?Product $product = null): void
{
    $store ??= test()->store;
    $product ??= test()->product;
    $conversation = DB::table('conversations')->insertGetId(['store_id' => $store->id, 'customer_phone' => $phone, 'last_session_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

    foreach (['user', 'assistant'] as $role) {
        DB::table('whatsapp_messages')->insert(['store_id' => $store->id, 'customer_phone' => $phone, 'role' => $role, 'content' => 'x', 'created_at' => $at, 'updated_at' => $at]);
    }

    DB::table('conversation_funnel_states')->insert(['conversation_id' => $conversation, 'product_id' => $product->id, 'sales_funnel_id' => SalesFunnel::where('product_id', $product->id)->value('id'),
        'stage' => GuidedFunnel::STAGE, 'stage_interactions' => 0, 'stage_entered_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

    $customer = Customer::create(['store_id' => $store->id, 'customer_phone' => $phone]);
    $time = CarbonImmutable::parse($at, 'UTC');
    $payment = DB::table('payments')->insertGetId(['store_id' => $store->id, 'customer_id' => $customer->id, 'product_id' => $product->id, 'plan_name' => 'Mensual', 'amount' => 19900,
        'currency' => 'COP', 'duration_days' => 30, 'status' => $paid ? 'confirmed' : 'pending', 'reviewed_at' => $paid ? $time->addDays(2) : null,
        'created_at' => $time->addMinutes(5), 'updated_at' => $time->addMinutes(5)]);

    if ($paid) {
        DB::table('payment_receipts')->insert(['store_id' => $store->id, 'payment_id' => $payment, 'file_hash' => Str::random(40), 'created_at' => $time->addDay(), 'updated_at' => $time->addDay()]);
    }
}

function ceExperiment(array $overrides = []): CommercialExperiment
{
    $experiment = CommercialExperiment::create(array_merge([
        'store_id' => test()->store->id, 'name' => 'Instrucciones de pago', 'baseline_from' => '2026-11-10 05:00:00', 'baseline_to' => '2026-11-24 05:00:00',
        'started_at' => '2026-12-03 05:00:00', 'capture_days' => 14, 'status' => CommercialExperiment::STATUS_RUNNING,
    ], $overrides));
    $experiment->products()->sync([test()->product->id]);

    return $experiment;
}

function ceFilter(string $from, string $to, ?int $version = null): ConversionFilter
{
    return new ConversionFilter(test()->store->id, test()->product->id, CarbonImmutable::parse($from, 'UTC'), CarbonImmutable::parse($to, 'UTC'), $version);
}

describe('the comparison', function () {
    it('measures both cohorts exactly as the dashboard does', function () {
        $a = ceFilter('2026-11-10 05:00:00', '2026-11-24 05:00:00');
        $b = ceFilter('2026-12-03 05:00:00', '2026-12-17 05:00:00');
        $now = CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC');
        $metrics = app(ConversionMetrics::class);

        $comparison = app(ConversionComparison::class)->compare($a, $b, $now);
        $rows = collect($comparison['rows'])->keyBy('key');

        expect($comparison['a']['summary'])->toBe($metrics->report($a, $now)->summary())
            ->and($comparison['b']['summary'])->toBe($metrics->report($b, $now)->summary())
            ->and($rows['conversion_general_pct']['a'])->toBe(50.0)
            ->and($rows['conversion_general_pct']['b'])->toBe(66.67)
            ->and($rows['conversion_general_pct']['difference'])->toBe(16.67)
            ->and($rows['prospectos']['difference'])->toBe(1)
            ->and($comparison['both_mature'])->toBeTrue()
            ->and($comparison['volume_sufficient'])->toBeTrue();
    });

    it('only compares cohorts of the same product', function () {
        $other = ceProduct($this->store, 'Otro');

        expect(fn () => app(ConversionComparison::class)->compare(ceFilter('2026-11-10 05:00:00', '2026-11-24 05:00:00'),
            new ConversionFilter($this->store->id, $other->id, CarbonImmutable::parse('2026-12-03', 'UTC'), CarbonImmutable::parse('2026-12-17', 'UTC'))))
            ->toThrow(InvalidArgumentException::class);
    });

    it('reads too little volume when the second cohort chose fewer plans', function () {
        $comparison = app(ConversionComparison::class)->compare(ceFilter('2026-11-10 05:00:00', '2026-11-24 05:00:00'), ceFilter('2026-12-03 05:00:00', '2026-12-05 05:00:00'));

        expect($comparison['volume_sufficient'])->toBeFalse();
    });
});

describe('an experiment', function () {
    it('gives its baseline and its capture, 14 or 28 days from T0', function () {
        $experiment = ceExperiment();
        $cohorts = app(ConversionExperiments::class)->cohorts($experiment, $this->product->id);

        expect($cohorts['baseline']->from->toDateTimeString())->toBe('2026-11-10 05:00:00')
            ->and($cohorts['baseline']->to->toDateTimeString())->toBe('2026-11-24 05:00:00')
            ->and($cohorts['experiment']->from->toDateTimeString())->toBe('2026-12-03 05:00:00')
            ->and($cohorts['experiment']->to->toDateTimeString())->toBe('2026-12-17 05:00:00');

        $experiment->update(['capture_days' => 28]);

        expect(app(ConversionExperiments::class)->cohorts($experiment->fresh(), $this->product->id)['experiment']->to->toDateTimeString())->toBe('2026-12-31 05:00:00');
    });

    it('refuses what would mix or contaminate its cohorts', function (Closure $case, string $problem) {
        [$products, $from, $to, $start, $status] = $case();

        expect(app(ConversionExperiments::class)->problem($this->store->id, $products, $from, $to, $start, $status))->toBe($problem);
    })->with([
        'sin productos' => [fn () => [[], null, null, null, 'draft'], 'Elige al menos un producto.'],
        'producto de otra tienda' => [fn () => [[ceProduct(makeStore(), 'Ajeno')->id], null, null, null, 'draft'], 'Solo productos de la tienda con embudo guiado.'],
        'producto sin embudo guiado' => [fn () => [[ceProduct(test()->store, 'Etapas', guided: false)->id], null, null, null, 'draft'], 'Solo productos de la tienda con embudo guiado.'],
        'base al revés' => [fn () => [[test()->product->id], CarbonImmutable::parse('2026-11-24'), CarbonImmutable::parse('2026-11-10'), CarbonImmutable::parse('2026-12-10'), 'draft'], 'La línea base debe terminar después de empezar.'],
        'T0 dentro de la maduración' => [fn () => [[test()->product->id], CarbonImmutable::parse('2026-11-10 05:00'), CarbonImmutable::parse('2026-11-24 05:00'), CarbonImmutable::parse('2026-12-03 04:59'), 'draft'],
            'El experimento debe empezar al menos 9 días después del fin de la línea base: así ninguna persona de la base ve el cambio dentro de su ventana.'],
        'otro en curso' => [function () {
            ceExperiment();

            return [[test()->product->id], CarbonImmutable::parse('2026-11-10 05:00'), CarbonImmutable::parse('2026-11-24 05:00'), CarbonImmutable::parse('2026-12-03 05:00'), 'running'];
        }, 'Ya hay un experimento en curso con alguno de estos productos.'],
    ]);

    it('accepts a valid one', function () {
        expect(app(ConversionExperiments::class)->problem($this->store->id, [$this->product->id], CarbonImmutable::parse('2026-11-10 05:00'), CarbonImmutable::parse('2026-11-24 05:00'), CarbonImmutable::parse('2026-12-03 05:00'), 'running'))->toBeNull();
    });

    it('keeps its baseline and T0 once it ran, and only moves forward', function () {
        $experiment = ceExperiment();

        expect(fn () => $experiment->update(['started_at' => '2026-12-04 05:00:00']))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $experiment->fresh()->update(['status' => CommercialExperiment::STATUS_DRAFT]))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $experiment->fresh()->update(['capture_days' => 21]))->toThrow(InvalidArgumentException::class);

        $experiment->fresh()->update(['status' => CommercialExperiment::STATUS_CLOSED, 'decision' => 'mantener']);

        expect($experiment->fresh()->status)->toBe(CommercialExperiment::STATUS_CLOSED);
    });
});

describe('the experiments panel', function () {
    it('creates an operator\'s experiment in their own store, with its products', function () {
        $other = makeStore();

        Livewire::actingAs($this->operator)->test(CreateCommercialExperiment::class)
            ->fillForm(['store_id' => $other->id, 'name' => 'Instrucciones de pago', 'product_ids' => [$this->product->id],
                'baseline_from' => '2026-11-10 00:00', 'baseline_to' => '2026-11-24 00:00', 'started_at' => '2026-12-03 00:00', 'capture_days' => 14, 'status' => 'running'])
            ->call('create')
            ->assertHasNoFormErrors();

        $experiment = CommercialExperiment::sole();

        expect($experiment->store_id)->toBe($this->store->id)
            ->and($experiment->created_by)->toBe($this->operator->id)
            ->and($experiment->started_at->toDateTimeString())->toBe('2026-12-03 05:00:00')
            ->and($experiment->products->pluck('id')->all())->toBe([$this->product->id]);
    });

    it('saves nothing that breaks the rules, and says why', function () {
        Livewire::actingAs($this->operator)->test(CreateCommercialExperiment::class)
            ->fillForm(['name' => 'Demasiado pronto', 'product_ids' => [$this->product->id],
                'baseline_from' => '2026-11-10 00:00', 'baseline_to' => '2026-11-24 00:00', 'started_at' => '2026-11-30 00:00', 'capture_days' => 14, 'status' => 'draft'])
            ->call('create')
            ->assertNotified('El experimento debe empezar al menos 9 días después del fin de la línea base: así ninguna persona de la base ve el cambio dentro de su ventana.');

        expect(CommercialExperiment::count())->toBe(0);
    });

    it('shows and opens only the store\'s own experiments', function () {
        $own = ceExperiment();
        $otherStore = makeStore();
        $foreign = CommercialExperiment::create(['store_id' => $otherStore->id, 'name' => 'Ajeno', 'baseline_from' => '2026-11-10 05:00:00', 'baseline_to' => '2026-11-24 05:00:00', 'started_at' => '2026-12-03 05:00:00']);

        Livewire::actingAs($this->operator)->test(ListCommercialExperiments::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$foreign]);

        $this->actingAs($this->operator)->get(\App\Filament\Resources\CommercialExperiments\CommercialExperimentResource::getUrl('edit', ['record' => $foreign]))->assertNotFound();
    });

    it('keeps a running experiment\'s baseline and start out of the form', function () {
        $experiment = ceExperiment();

        Livewire::actingAs($this->operator)->test(EditCommercialExperiment::class, ['record' => $experiment->getRouteKey()])
            ->assertFormFieldDisabled('started_at')
            ->assertFormFieldDisabled('baseline_from')
            ->assertFormFieldDisabled('product_ids')
            ->fillForm(['status' => 'closed', 'decision' => 'mantener', 'decision_note' => 'Más comprobantes'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($experiment->fresh()->status)->toBe('closed')
            ->and($experiment->fresh()->started_at->toDateTimeString())->toBe('2026-12-03 05:00:00');
    });
});

describe('the comparison page', function () {
    it('compares an experiment with its baseline, product by product', function () {
        $experiment = ceExperiment();
        $this->actingAs($this->operator);

        $cohorts = ConversionComparisonPage::cohorts(['product_id' => $this->product->id, 'mode' => 'experimento', 'experiment_id' => $experiment->id]);

        expect($cohorts['a']->from->toDateTimeString())->toBe('2026-11-10 05:00:00')
            ->and($cohorts['b']->from->toDateTimeString())->toBe('2026-12-03 05:00:00');

        Livewire::test(ConversionComparisonTable::class, ['pageFilters' => ['product_id' => $this->product->id, 'mode' => 'experimento', 'experiment_id' => $experiment->id]])
            ->assertSee('Conversión a pago confirmado (principal)')
            ->assertSee('50,00 %')
            ->assertSee('66,67 %')
            ->assertSee('16,67 pp')
            ->assertSee('T0: 03/12/2026 00:00');
    });

    it('compares two periods and two versions in one period', function () {
        $this->actingAs($this->operator);

        $periods = ConversionComparisonPage::cohorts(['product_id' => $this->product->id, 'mode' => 'periodos', 'a_from' => '2026-11-10', 'a_until' => '2026-11-23', 'b_from' => '2026-12-03', 'b_until' => '2026-12-16']);
        $versions = ConversionComparisonPage::cohorts(['product_id' => $this->product->id, 'mode' => 'versiones', 'a_from' => '2026-11-10', 'a_until' => '2026-12-16', 'version_a' => 1, 'version_b' => 2]);

        expect($periods['b']->to->toDateTimeString())->toBe('2026-12-17 05:00:00')
            ->and([$versions['a']->version, $versions['b']->version])->toBe([1, 2])
            ->and($versions['a']->from)->toEqual($versions['b']->from);
    });

    it('says what is missing and never compares another store\'s experiment', function () {
        $foreignStore = makeStore();
        $foreign = CommercialExperiment::create(['store_id' => $foreignStore->id, 'name' => 'Ajeno', 'baseline_from' => '2026-11-10 05:00:00', 'baseline_to' => '2026-11-24 05:00:00', 'started_at' => '2026-12-03 05:00:00']);
        $this->actingAs($this->operator);

        expect(ConversionComparisonPage::cohorts(['mode' => 'experimento']))->toBe('Elige un producto de la tienda con embudo guiado.')
            ->and(ConversionComparisonPage::cohorts(['product_id' => $this->product->id, 'mode' => 'experimento', 'experiment_id' => $foreign->id]))->toBe('Elige un experimento de este producto.')
            ->and(ConversionComparisonPage::cohorts(['product_id' => $this->product->id, 'mode' => 'periodos', 'a_from' => '2026-11-10']))->toBe('Faltan las fechas del período.')
            ->and(ConversionComparisonPage::cohorts(['product_id' => $this->product->id, 'mode' => 'versiones', 'a_from' => '2026-11-10', 'a_until' => '2026-11-23']))->toBe('Elige las dos versiones.');

        Livewire::test(ConversionComparisonTable::class, ['pageFilters' => ['mode' => 'experimento']])->assertSee('Elige un producto de la tienda con embudo guiado.');
    });
});

describe('the exports', function () {
    it('mask the phones, keeping the first two and the last four digits', function () {
        expect(ConversionCsv::mask('573005550001'))->toBe('57******0001')
            ->and(ConversionCsv::mask('12345'))->toBe('*****');
    });

    it('download the dashboard\'s prospects, masked, and its columns', function () {
        $this->actingAs($this->operator);
        $filters = ['product_id' => $this->product->id, 'period' => 'rango', 'from' => '2026-11-10', 'until' => '2026-11-23'];

        Livewire::test(ConversionDashboard::class, ['filters' => $filters])
            ->callAction('exportProspects')
            ->assertFileDownloaded(contentType: 'text/csv; charset=UTF-8');

        $csv = app(ConversionCsv::class)->prospects(app(ConversionMetrics::class)->report(ConversionDashboard::filter($filters)), 'America/Bogota');

        expect($csv)->toContain('57******0001')
            ->and($csv)->not->toContain('573005550001')
            ->and(str_getcsv(strtok($csv, "\n")))->toBe(['telefono', 'entrada', 'version', 'tipo_entrada', 'instrumentada', 'origen_tipo', 'origen_id', 'respondio', 'plan_7d', 'comprobante_7d', 'estado', 'madura', 'expuesto_oferta', 'presentacion', 'eligio_plan', 'envio_comprobante', 'pago_confirmado', 'estado_actual']);

        Livewire::test(ConversionDashboard::class, ['filters' => $filters])->callAction('exportSummary')->assertFileDownloaded();
    });

    it('download nothing while a filter is missing', function () {
        $this->actingAs($this->operator);

        Livewire::test(ConversionDashboard::class, ['filters' => ['product_id' => $this->product->id, 'period' => 'rango', 'from' => '2026-11-10']])
            ->callAction('exportProspects')
            ->assertNoFileDownloaded()
            ->assertNotified('Falta la fecha «Hasta (incluido)».');
    });

    it('download the comparison', function () {
        $experiment = ceExperiment();
        $this->actingAs($this->operator);

        Livewire::test(ConversionComparisonPage::class, ['filters' => ['product_id' => $this->product->id, 'mode' => 'experimento', 'experiment_id' => $experiment->id]])
            ->callAction('exportComparison')
            ->assertFileDownloaded();
    });
});
