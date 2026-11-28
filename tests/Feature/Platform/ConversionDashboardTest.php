<?php

/*
 * The conversion dashboard only presents ConversionMetrics: one product of
 * the user's store (a super admin picks the store), its numbers, its rates
 * only once mature, and the people lost at a stage with their conversation.
 */

use App\Filament\Pages\ConversionDashboard;
use App\Filament\Widgets\Conversion\ConversionBlocksTable;
use App\Filament\Widgets\Conversion\ConversionDailyChart;
use App\Filament\Widgets\Conversion\ConversionFunnelChart;
use App\Filament\Widgets\Conversion\ConversionLossesTable;
use App\Filament\Widgets\Conversion\ConversionStats;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesFunnel;
use App\Models\Store;
use App\Models\Topic;
use App\Models\User;
use App\Platform\Commerce\ConversionReport;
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
    return array_merge(['product_id' => test()->product->id, 'from' => '2026-11-10', 'until' => '2026-11-23', 'loss' => ConversionReport::LOSS_NO_RECEIPT], $overrides);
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

it('shows the service\'s numbers, with the rate once the cohort is mature', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters()])
        ->assertSee('Prospectos únicos')
        ->assertSee('50,00 %')
        ->assertSee('Cohorte madura');

    $this->travelTo('2026-12-02 12:00:00');

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters(['until' => '2026-11-24'])])
        ->assertDontSee('50,00 %')
        ->assertSee('Observado: final desde el 04/12/2026 00:00');
});

it('asks for a product before measuring', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters(['product_id' => null])])->assertSee('Elige un producto');
});

it('draws the funnel, the days and the three-day blocks', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionFunnelChart::class, ['pageFilters' => cdFilters()])->assertSee('Enviaron comprobante');
    Livewire::test(ConversionDailyChart::class, ['pageFilters' => cdFilters()])->assertSee('Todos los días están maduros.');
    Livewire::test(ConversionBlocksTable::class, ['pageFilters' => cdFilters()])
        ->assertSee('10/11/2026')
        ->assertSee('50,00 %');
});

it('lists who was lost at the stage chosen and opens the conversation', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionLossesTable::class, ['pageFilters' => cdFilters()])
        ->assertSee('Eligieron plan, sin comprobante')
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
    'sin fecha inicial' => ['from', 'Falta la fecha «Entradas desde».'],
    'sin fecha final' => ['until', 'Falta la fecha «Entradas hasta (incluido)».'],
]);

it('asks a super admin for the store first', function () {
    $this->actingAs(User::factory()->create(['store_id' => null, 'is_super_admin' => true]));

    Livewire::test(ConversionStats::class, ['pageFilters' => cdFilters()])->assertSee('Elige una tienda.');
});

it('says in both tables which filter is missing', function (string $table, array $missing, string $message) {
    $this->actingAs($this->operator);

    Livewire::test($table, ['pageFilters' => cdFilters($missing)])->assertSee($message);
})->with([
    'bloques sin producto' => [ConversionBlocksTable::class, ['product_id' => null], 'Elige un producto.'],
    'bloques sin fecha inicial' => [ConversionBlocksTable::class, ['from' => null], 'Falta la fecha «Entradas desde».'],
    'bloques sin fecha final' => [ConversionBlocksTable::class, ['until' => ''], 'Falta la fecha «Entradas hasta (incluido)».'],
    'pérdidas sin producto' => [ConversionLossesTable::class, ['product_id' => null], 'Elige un producto.'],
    'pérdidas sin fecha inicial' => [ConversionLossesTable::class, ['from' => ''], 'Falta la fecha «Entradas desde».'],
    'pérdidas sin fecha final' => [ConversionLossesTable::class, ['until' => null], 'Falta la fecha «Entradas hasta (incluido)».'],
]);

it('keeps the default empty text of the tables once measured', function () {
    $this->actingAs($this->operator);

    Livewire::test(ConversionLossesTable::class, ['pageFilters' => cdFilters(['loss' => ConversionReport::LOSS_NO_PLAN])])
        ->assertDontSee('Elige un producto.')
        ->assertDontSee('Falta la fecha');
});
