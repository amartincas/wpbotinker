<?php

/*
 * The conversion dashboard only presents ConversionMetrics: one product of
 * the user's store (a super admin picks the store), its numbers from the
 * first prospect on, and the people behind them with their conversation.
 */

use App\Filament\Pages\ConversionDashboard;
use App\Filament\Widgets\Conversion\ConversionDailyChart;
use App\Filament\Widgets\Conversion\ConversionFunnelChart;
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
use App\Platform\Funnel\FunnelDefinition;
use App\Platform\Funnel\GuidedFunnel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-04 12:00:00');
    $this->store = makeStore(['conversation_mode' => Store::MODE_KNOWLEDGE]);
    Topic::create(['store_id' => $this->store->id, 'key' => 'tema', 'label' => 'Tema', 'instructions' => 'I']);
    $this->product = cdProduct($this->store, 'Coach');
    cdVersion($this->product, GuidedFunnel::definition('INSTRUCCION', 1));
    $this->operator = User::factory()->create(['store_id' => $this->store->id, 'is_super_admin' => false]);

    // Two prospects: one paid, one chose a plan and sent nothing.
    cdEnter('573001110001', '2026-11-11 10:00:00');
    cdPayment('573001110001', '2026-11-11 10:05:00', 'confirmed', '2026-11-12 10:00:00', '2026-11-13 10:00:00');
    cdEnter('573001110002', '2026-11-12 10:00:00');
    cdPayment('573001110002', '2026-11-12 10:05:00', 'pending');
});

function cdProduct(Store $store, string $name): Product
{
    return Product::create(['store_id' => $store->id, 'domain_key' => 'tema', 'name' => $name, 'description' => 'D', 'price' => 0, 'stock' => 1, 'access_mode' => Product::ACCESS_SUBSCRIPTION]);
}

function cdVersion(Product $product, array $definition): SalesFunnel
{
    return SalesFunnel::create(['product_id' => $product->id, 'version' => (int) SalesFunnel::where('product_id', $product->id)->max('version') + 1,
        'definition' => $definition, 'product_snapshot' => ['opening_message' => 'Presentación'], 'published_at' => '2026-11-01 00:00:00']);
}

function cdEnter(string $phone, string $at): void
{
    $store = test()->store;
    $conversation = DB::table('conversations')->insertGetId(['store_id' => $store->id, 'customer_phone' => $phone, 'last_session_at' => $at, 'created_at' => $at, 'updated_at' => $at]);

    foreach (['user' => 'Quiero conocer el coach', 'assistant' => 'PRESENTACION-DEL-PRODUCTO'] as $role => $content) {
        DB::table('whatsapp_messages')->insert(['store_id' => $store->id, 'customer_phone' => $phone, 'role' => $role, 'content' => $content, 'created_at' => $at, 'updated_at' => $at]);
    }

    DB::table('conversation_funnel_states')->insert(['conversation_id' => $conversation, 'product_id' => test()->product->id,
        'sales_funnel_id' => SalesFunnel::where('product_id', test()->product->id)->value('id'),
        'stage' => GuidedFunnel::STAGE, 'stage_interactions' => 0, 'stage_entered_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
}

function cdPayment(string $phone, string $at, string $status, ?string $receipt = null, ?string $reviewed = null): void
{
    $customer = Customer::firstOrCreate(['store_id' => test()->store->id, 'customer_phone' => $phone]);
    $payment = DB::table('payments')->insertGetId(['store_id' => test()->store->id, 'customer_id' => $customer->id, 'product_id' => test()->product->id,
        'plan_name' => 'Mensual', 'amount' => 19900, 'currency' => 'COP', 'duration_days' => 30, 'status' => $status,
        'receipt_submitted_at' => $receipt, 'reviewed_at' => $reviewed, 'created_at' => $at, 'updated_at' => $at]);

    if ($receipt !== null) {
        DB::table('payment_receipts')->insert(['store_id' => test()->store->id, 'payment_id' => $payment, 'file_hash' => Str::random(40), 'created_at' => $receipt, 'updated_at' => $receipt]);
    }
}

function cdFilters(array $overrides = []): array
{
    return array_merge(['product_id' => test()->product->id, 'period' => 'rango', 'from' => '2026-11-10', 'until' => '2026-11-23'], $overrides);
}

it('opens for an operator, not for a user without a store', function () {
    $this->actingAs($this->operator)->get(ConversionDashboard::getUrl())->assertOk()->assertSee('Conversión comercial');
    $this->actingAs(User::factory()->create(['store_id' => null, 'is_super_admin' => false]))->get(ConversionDashboard::getUrl())->assertForbidden();
});

it('offers only the store\'s guided funnel products, and measures nothing of another store', function () {
    $stages = cdProduct($this->store, 'Por etapas');
    cdVersion($stages, ['name' => 'N', 'goal' => 'G', 'stages' => [['key' => 'a', 'type' => 'ai', 'goal' => 'g', 'instructions' => 'i']]]);
    $other = makeStore();
    Topic::create(['store_id' => $other->id, 'key' => 'tema', 'label' => 'Tema', 'instructions' => 'I']);
    $foreign = cdProduct($other, 'Ajeno');
    cdVersion($foreign, GuidedFunnel::definition('X', 1));

    $this->actingAs($this->operator);

    expect(app(\App\Platform\Commerce\ConversionMetrics::class)->products($this->store->id))->toBe([$this->product->id => 'Coach'])
        ->and(ConversionDashboard::filter(cdFilters(['product_id' => $foreign->id])))->toBeNull()
        ->and(ConversionDashboard::filter(cdFilters(['store_id' => $other->id, 'product_id' => $foreign->id])))->toBeNull()
        ->and(ConversionDashboard::filter(cdFilters())->storeId)->toBe($this->store->id);
});

it('lets a super admin measure the store chosen', function () {
    $this->actingAs(User::factory()->create(['store_id' => null, 'is_super_admin' => true]));

    expect(ConversionDashboard::filter(cdFilters()))->toBeNull()
        ->and(ConversionDashboard::filter(cdFilters(['store_id' => $this->store->id]))->productId)->toBe($this->product->id);
});

it('shows the service\'s numbers, both rates, right away', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters()])
        ->assertSee('Prospectos únicos')
        ->assertSee('Conversión comercial')
        ->assertSee('50,00 %')
        ->assertSee('cohorte completa');

    // An open cohort shows its numbers too, saying when the validated rate is final.
    $this->travelTo('2026-12-02 12:00:00');

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters(['until' => '2026-11-24'])])
        ->assertSee('50,00 %')
        ->assertSee('cohorte abierta: definitiva desde el 04/12/2026 00:00');
});

it('asks for a product before measuring', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters(['product_id' => null])])->assertSee('Elige un producto');
});

it('draws the funnel and the days, one day as that day\'s numbers', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionFunnelChart::class, ['pageFilters' => cdFilters()])->assertSee('Enviaron comprobante');
    Livewire::test(ConversionJourneyTable::class, ['pageFilters' => cdFilters()])->assertSee('Recibieron la presentación comercial')->assertSee('Pago confirmado');
    Livewire::test(ConversionDailyChart::class, ['pageFilters' => cdFilters()])->assertSee('Por día de llegada');
    Livewire::test(ConversionDailyChart::class, ['pageFilters' => cdFilters(['from' => '2026-11-11', 'until' => '2026-11-11'])])->assertSee('Resultados del día');
});

it('lists who did not go on from the stage chosen and opens the conversation', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionProspectsTable::class, ['pageFilters' => cdFilters(), 'group' => 'lost:comprobante'])
        ->assertSee('No avanzaron a: enviaron comprobante')
        ->assertSee('573001110002')
        ->assertDontSee('573001110001')
        ->mountAction(TestAction::make('conversation')->table('573001110002'))
        ->assertMountedActionModalSee('Conversación con 573001110002')
        ->assertMountedActionModalSee('PRESENTACION-DEL-PRODUCTO');
});

it('measures nothing while a date is missing, and says which', function (string $field, string $message) {
    $this->actingAs($this->operator);

    expect(ConversionDashboard::filter(cdFilters([$field => null])))->toBeNull()
        ->and(ConversionDashboard::filter(cdFilters([$field => ''])))->toBeNull();

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters([$field => null])])
        ->assertSee($message)
        ->assertDontSee('Prospectos únicos');
    Livewire::test(ConversionFunnelChart::class, ['pageFilters' => cdFilters([$field => ''])])->assertSee($message);
})->with([
    'sin fecha inicial' => ['from', 'Falta la fecha «Desde».'],
    'sin fecha final' => ['until', 'Falta la fecha «Hasta (incluido)».'],
]);

it('asks a super admin for the store first', function () {
    $this->actingAs(User::factory()->create(['store_id' => null, 'is_super_admin' => true]));

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters()])->assertSee('Elige una tienda.');
});

it('says in every table which filter is missing', function (string $table, array $missing, string $message) {
    $this->actingAs($this->operator);

    Livewire::test($table, ['pageFilters' => cdFilters($missing)])->assertSee($message);
})->with([
    'embudo sin producto' => [ConversionJourneyTable::class, ['product_id' => null], 'Elige un producto.'],
    'embudo sin fecha inicial' => [ConversionJourneyTable::class, ['from' => null], 'Falta la fecha «Desde».'],
    'respuestas sin fecha final' => [ConversionResponsesTable::class, ['until' => ''], 'Falta la fecha «Hasta (incluido)».'],
    'estados sin producto' => [ConversionStates::class, ['product_id' => null], 'Elige un producto.'],
    'prospectos sin fecha inicial' => [ConversionProspectsTable::class, ['from' => ''], 'Falta la fecha «Desde».'],
    'prospectos sin fecha final' => [ConversionProspectsTable::class, ['until' => null], 'Falta la fecha «Hasta (incluido)».'],
]);

it('keeps the default empty text of the tables once measured', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionProspectsTable::class, ['pageFilters' => cdFilters(), 'group' => 'lost:pago'])
        ->assertDontSee('Elige un producto.')
        ->assertDontSee('Falta la fecha');
});
