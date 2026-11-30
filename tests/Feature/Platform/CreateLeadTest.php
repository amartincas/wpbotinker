<?php

/*
 * A lead created by hand in the panel. In a sales store it takes the value
 * and the product from the catalog, as the bot does. A knowledge store has
 * no catalog prices (its products carry a technical price of 0): its manual
 * leads never take a value or a product from the catalog, so Meta never
 * receives a Purchase that only that technical price made up.
 */

use App\Filament\Resources\Leads\Pages\CreateLead;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

const CL_PHONE = '573004445566';

beforeEach(function () {
    fakeExternalApis();

    $meta = ['meta_dataset_id' => 'DATASET-1', 'meta_capi_access_token' => 'capi-token', 'meta_capi_currency' => 'COP', 'wa_business_account_id' => 'WABA-1'];
    $this->sales = makeStore(['name' => 'Tienda de ventas', 'conversation_mode' => Store::MODE_SALES] + $meta);
    $this->knowledge = makeStore(['name' => 'Tienda de conocimiento', 'conversation_mode' => Store::MODE_KNOWLEDGE] + $meta);

    $this->shoes = Product::create(['store_id' => $this->sales->id, 'name' => 'Zapatos', 'description' => 'Cuero', 'price' => 120000, 'stock' => 5]);
    $this->advisor = Product::create(['store_id' => $this->knowledge->id, 'name' => 'Asesor', 'description' => 'Servicio', 'price' => 0, 'type' => 'service', 'stock' => 1]);

    // The customer came from an ad: Meta can attribute both events.
    foreach ([$this->sales, $this->knowledge] as $store) {
        Conversation::create(['store_id' => $store->id, 'customer_phone' => CL_PHONE, 'last_session_at' => now(), 'ctwa_clid' => "CLID-{$store->id}"]);
    }
});

function clOperator(Store $store): User
{
    return User::factory()->create(['store_id' => $store->id, 'is_super_admin' => false]);
}

function clCreate(User $user, array $data): void
{
    Livewire::actingAs($user)->test(CreateLead::class)
        ->fillForm(array_merge(['customer_name' => 'Ana', 'customer_phone' => CL_PHONE, 'summary' => 'Venta por teléfono'], $data))
        ->call('create')
        ->assertHasNoFormErrors();
}

/** @return list<array{event: string, custom_data: array|null}> the Conversions API events sent */
function clEvents(): array
{
    return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/events'))
        ->map(fn ($pair) => ['event' => $pair[0]->data()['data'][0]['event_name'], 'custom_data' => $pair[0]->data()['data'][0]['custom_data'] ?? null])
        ->values()->all();
}

function clPurchases(): array
{
    return array_values(array_filter(clEvents(), fn (array $event) => $event['event'] === 'Purchase'));
}

describe('a sales store', function () {
    it('takes the price and the product from the catalog', function () {
        clCreate(clOperator($this->sales), ['product_service_name' => 'Zapatos de cuero talla 40']);

        $lead = Lead::sole();

        expect((float) $lead->sale_value)->toBe(120000.0)
            ->and($lead->product_id)->toBe($this->shoes->id)
            ->and($lead->ctwa_clid)->toBe("CLID-{$this->sales->id}")
            ->and(clPurchases())->toBe([['event' => 'Purchase', 'custom_data' => ['value' => 120000.0, 'currency' => 'COP']]]);
    });

    it('keeps the amount the operator typed', function () {
        clCreate(clOperator($this->sales), ['product_service_name' => 'Zapatos', 'sale_value' => 95000]);

        $lead = Lead::sole();

        expect((float) $lead->sale_value)->toBe(95000.0)
            ->and($lead->product_id)->toBeNull()
            ->and(clPurchases())->toBe([['event' => 'Purchase', 'custom_data' => ['value' => 95000.0, 'currency' => 'COP']]]);
    });
});

describe('a knowledge store', function () {
    it('leaves the value and the product empty when a product is named', function () {
        clCreate(clOperator($this->knowledge), ['product_service_name' => 'Asesor mensual']);

        $lead = Lead::sole();

        expect($lead->sale_value)->toBeNull()
            ->and($lead->product_id)->toBeNull()
            ->and($lead->product_service_name)->toBe('Asesor mensual');
    });

    it('sends the Lead but no Purchase made up by the technical price', function () {
        clCreate(clOperator($this->knowledge), ['product_service_name' => 'Asesor']);

        expect(array_column(clEvents(), 'event'))->toBe(['LeadSubmitted'])
            ->and(Lead::sole()->meta_capi_sent_at)->not->toBeNull();
    });

    it('treats a typed 0 as no sale', function () {
        clCreate(clOperator($this->knowledge), ['product_service_name' => 'Asesor', 'sale_value' => 0]);

        expect(Lead::sole()->sale_value)->toBeNull()
            ->and(clPurchases())->toBe([]);
    });

    it('keeps the amount the operator typed, without a product from the catalog, and reports it', function () {
        clCreate(clOperator($this->knowledge), ['product_service_name' => 'Asesor', 'sale_value' => 19900]);

        $lead = Lead::sole();

        expect((float) $lead->sale_value)->toBe(19900.0)
            ->and($lead->product_id)->toBeNull()
            ->and(clPurchases())->toBe([['event' => 'Purchase', 'custom_data' => ['value' => 19900.0, 'currency' => 'COP']]]);
    });
});

describe('the help of the sale value', function () {
    $sales = 'Se resuelve solo del catálogo si coincide con "Product / Service Name"';
    $knowledge = 'En esta tienda no se toma del catálogo: escríbelo solo si corresponde a una venta real.';

    it('explains the catalog resolution to a sales store operator', function () use ($sales, $knowledge) {
        Livewire::actingAs(clOperator($this->sales))->test(CreateLead::class)
            ->assertSee($sales)
            ->assertDontSee($knowledge);
    });

    it('asks a knowledge store operator for a real amount, never the catalog one', function () use ($sales, $knowledge) {
        Livewire::actingAs(clOperator($this->knowledge))->test(CreateLead::class)
            ->assertSee($knowledge)
            ->assertSee('Vacío o 0 no cuenta como venta.')
            ->assertDontSee($sales);
    });

    it('follows the store a super admin chooses', function () use ($sales, $knowledge) {
        $admin = User::factory()->create(['store_id' => null, 'is_super_admin' => true]);

        Livewire::actingAs($admin)->test(CreateLead::class)
            ->assertSee($sales)
            ->fillForm(['store_id' => $this->knowledge->id])
            ->assertSee($knowledge)
            ->assertDontSee($sales)
            ->fillForm(['store_id' => $this->sales->id])
            ->assertSee($sales)
            ->assertDontSee($knowledge);
    });

    it('keeps it when editing a knowledge store lead', function () use ($sales, $knowledge) {
        $lead = Lead::create(['store_id' => $this->knowledge->id, 'customer_name' => 'Ana', 'customer_phone' => CL_PHONE, 'summary' => 'Venta']);

        Livewire::actingAs(clOperator($this->knowledge))->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->assertSee($knowledge)
            ->assertDontSee($sales);
    });
});

it('creates an operator lead in their own store, even if another store is sent', function () {
    Livewire::actingAs(clOperator($this->sales))->test(CreateLead::class)
        ->assertFormFieldHidden('store_id')
        ->fillForm(['customer_name' => 'Ana', 'customer_phone' => CL_PHONE, 'summary' => 'Venta', 'product_service_name' => 'Zapatos'])
        ->set('data.store_id', $this->knowledge->id)
        ->call('create')
        ->assertHasNoFormErrors();

    $lead = Lead::sole();

    expect($lead->store_id)->toBe($this->sales->id)
        ->and($lead->product_id)->toBe($this->shoes->id)
        ->and($lead->ctwa_clid)->toBe("CLID-{$this->sales->id}");
});

it('lets a super admin create the lead of the store chosen, with that store rules', function () {
    $admin = User::factory()->create(['store_id' => null, 'is_super_admin' => true]);

    clCreate($admin, ['store_id' => $this->knowledge->id, 'product_service_name' => 'Asesor']);

    $lead = Lead::sole();

    expect($lead->store_id)->toBe($this->knowledge->id)
        ->and($lead->sale_value)->toBeNull()
        ->and($lead->product_id)->toBeNull();
});
