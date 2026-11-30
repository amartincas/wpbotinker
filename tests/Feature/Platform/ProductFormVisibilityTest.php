<?php

/*
 * The product form shows only what applies to the product's context: the
 * catalog fields (price, type, stock, lead data) only for a store in sales
 * mode; the free replies' instructions and capability only while no guided
 * funnel is active; never the opening triggers, which nothing reads any more.
 * Hidden fields keep their stored values.
 */

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ManageProductFunnel;
use App\Models\Product;
use App\Models\Store;
use App\Models\Topic;
use App\Models\User;
use App\Platform\Funnel\GuidedFunnel;
use App\Platform\Funnel\SalesFunnelVersions;
use Livewire\Livewire;

const PFV_CATALOG = ['price', 'type', 'stock', 'required_customer_info'];

beforeEach(function () {
    fakeExternalApis();
    $this->sales = makeStore(['name' => 'Tienda de ventas', 'conversation_mode' => Store::MODE_SALES]);
    $this->knowledge = makeStore(['name' => 'Tienda de conocimiento', 'conversation_mode' => Store::MODE_KNOWLEDGE]);
    Topic::create(['store_id' => $this->knowledge->id, 'key' => 'tema', 'label' => 'Tema', 'instructions' => 'INSTRUCCIONES-TEMA']);
});

function pfvAdmin(): User
{
    return User::factory()->create(['store_id' => null, 'is_super_admin' => true]);
}

function pfvSubscriptionProduct(Store $store, array $overrides = []): Product
{
    return Product::create(array_merge([
        'store_id' => $store->id, 'domain_key' => 'tema', 'name' => 'Asesor', 'description' => 'Descripción', 'price' => 0, 'type' => 'service', 'stock' => 1,
        'access_mode' => Product::ACCESS_SUBSCRIPTION,
    ], $overrides));
}

it('keeps every catalog field of a sales store product', function () {
    $product = Product::create(['store_id' => $this->sales->id, 'name' => 'Zapatos', 'description' => 'Cuero', 'price' => 120000, 'type' => 'product', 'stock' => 5, 'required_customer_info' => 'nombre, dirección']);
    $operator = User::factory()->create(['store_id' => $this->sales->id, 'is_super_admin' => false]);

    $edit = Livewire::actingAs($operator)->test(EditProduct::class, ['record' => $product->getRouteKey()]);

    foreach ([...PFV_CATALOG, 'ai_sales_strategy', 'faq_context', 'meta_ad_ids', 'images'] as $field) {
        $edit->assertFormFieldVisible($field);
    }

    $edit->fillForm(['price' => 99000, 'stock' => 3])->call('save')->assertHasNoFormErrors();

    expect((float) $product->fresh()->price)->toBe(99000.0)->and($product->fresh()->stock)->toBe(3);
});

it('requires the price for a new sales store product', function () {
    Livewire::actingAs(pfvAdmin())->test(CreateProduct::class)
        ->fillForm(['store_id' => $this->sales->id, 'name' => 'Zapatos', 'description' => 'Cuero', 'price' => null])
        ->assertFormFieldVisible('price')
        ->call('create')
        ->assertHasFormErrors(['price' => 'required']);
});

it('hides the catalog fields of a knowledge store product and keeps the ones the Core reads', function () {
    $product = pfvSubscriptionProduct($this->knowledge);
    $operator = User::factory()->create(['store_id' => $this->knowledge->id, 'is_super_admin' => false]);

    $edit = Livewire::actingAs($operator)->test(EditProduct::class, ['record' => $product->getRouteKey()]);

    foreach (PFV_CATALOG as $field) {
        $edit->assertFormFieldHidden($field);
    }

    foreach (['ai_sales_strategy', 'faq_context', 'meta_ad_ids', 'images', 'domain_key'] as $field) {
        $edit->assertFormFieldVisible($field);
    }
});

it('creates a knowledge store product without a price, with the price the column needs', function () {
    Livewire::actingAs(pfvAdmin())->test(CreateProduct::class)
        ->fillForm(['store_id' => $this->knowledge->id])
        ->assertFormFieldHidden('price')
        ->fillForm(['name' => 'Asesor nuevo', 'description' => 'Descripción', 'domain_key' => 'tema'])
        ->call('create')
        ->assertHasNoFormErrors();

    $product = Product::where('name', 'Asesor nuevo')->sole();

    expect((float) $product->price)->toBe(0.0)->and($product->store_id)->toBe($this->knowledge->id);
});

it('keeps the stored catalog values of a knowledge store product when saving', function () {
    $product = pfvSubscriptionProduct($this->knowledge, ['price' => 50000, 'type' => 'product', 'stock' => 7, 'required_customer_info' => 'nombre']);
    $operator = User::factory()->create(['store_id' => $this->knowledge->id, 'is_super_admin' => false]);

    Livewire::actingAs($operator)->test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['name' => 'Asesor editado'])
        ->call('save')
        ->assertHasNoFormErrors();

    $product->refresh();

    expect($product->name)->toBe('Asesor editado')
        ->and((float) $product->price)->toBe(50000.0)
        ->and($product->type)->toBe('product')
        ->and($product->stock)->toBe(7)
        ->and($product->required_customer_info)->toBe('nombre');
});

it('shows every field while a super admin has not chosen the store', function () {
    $create = Livewire::actingAs(pfvAdmin())->test(CreateProduct::class);

    foreach (PFV_CATALOG as $field) {
        $create->assertFormFieldVisible($field);
    }
});

it('hides the free replies instructions and capability while a guided funnel is active, and keeps them', function () {
    $product = pfvSubscriptionProduct($this->knowledge, ['sample_instructions' => 'MUESTRA-GUARDADA', 'sample_closing_message' => 'CIERRE', 'commercial_instructions' => 'COMERCIAL']);
    $operator = User::factory()->create(['store_id' => $this->knowledge->id, 'is_super_admin' => false]);
    $edit = fn () => Livewire::actingAs($operator)->test(EditProduct::class, ['record' => $product->getRouteKey()]);

    $edit()->assertFormFieldVisible('sample_instructions')->assertFormFieldVisible('sample_capability_key');

    app(SalesFunnelVersions::class)->publish($product, GuidedFunnel::definition('INSTRUCCION', 2));

    $edit()
        ->assertFormFieldHidden('sample_instructions')
        ->assertFormFieldHidden('sample_capability_key')
        // Still read with a guided funnel: the offer's closing, the commercial
        // resources' selection, the opening, the payment's activation.
        ->assertFormFieldVisible('sample_closing_message')
        ->assertFormFieldVisible('commercial_instructions')
        ->assertFormFieldVisible('opening_message')
        ->assertFormFieldVisible('activation_message')
        ->assertFormFieldVisible('required_facts')
        ->fillForm(['name' => 'Asesor con embudo'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($product->fresh()->sample_instructions)->toBe('MUESTRA-GUARDADA');
});

it('never shows the opening triggers, and keeps the stored ones', function () {
    $product = pfvSubscriptionProduct($this->knowledge, ['opening_message' => 'Hola', 'opening_triggers' => ['Quiero saber']]);
    $operator = User::factory()->create(['store_id' => $this->knowledge->id, 'is_super_admin' => false]);

    Livewire::actingAs($operator)->test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormFieldDoesNotExist('opening_triggers')
        ->fillForm(['opening_message' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($product->fresh()->opening_triggers)->toBe(['Quiero saber']);

    app(SalesFunnelVersions::class)->publish($product->fresh(), GuidedFunnel::definition('INSTRUCCION', 2));

    Livewire::actingAs($operator)->test(ManageProductFunnel::class, ['record' => $product->getRouteKey()])
        ->assertDontSee('Activadores del mensaje inicial');
});
