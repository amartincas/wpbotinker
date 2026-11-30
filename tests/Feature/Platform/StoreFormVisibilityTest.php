<?php

/*
 * The store forms (the edit wizard and the create form) show only what the
 * store's mode reads: the welcome, the topic messages and the payment
 * instructions only in knowledge mode, where the Core uses them; the shared
 * settings in both. The personality is no field any more (nothing reads it).
 * Fields a form does not show keep their stored values.
 */

use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Stores\Pages\ViewStore;
use App\Models\Store;
use App\Models\User;
use Livewire\Livewire;

const SFV_KNOWLEDGE_ONLY = ['payment_instructions', 'welcome_message', 'topic_prompt_message', 'topic_unavailable_message'];

// The edit wizard's shared settings (the store's name is set when creating it).
const SFV_SHARED = ['system_prompt', 'ai_provider', 'ai_model', 'ai_api_key', 'wa_phone_number_id', 'wa_business_account_id', 'wa_access_token', 'wa_verify_token', 'wa_app_secret', 'meta_dataset_id', 'meta_capi_access_token', 'meta_capi_currency', 'alert_phone', 'conversation_mode'];

beforeEach(function () {
    fakeExternalApis();
    $this->admin = User::factory()->create(['store_id' => null, 'is_super_admin' => true]);
});

function sfvEdit(Store $store)
{
    return Livewire::actingAs(test()->admin)->test(EditStore::class, ['record' => $store->getRouteKey()]);
}

it('shows a sales store only the settings its flow reads', function () {
    $edit = sfvEdit(makeStore(['conversation_mode' => Store::MODE_SALES]));

    foreach (SFV_SHARED as $field) {
        $edit->assertFormFieldVisible($field);
    }

    foreach (SFV_KNOWLEDGE_ONLY as $field) {
        $edit->assertFormFieldHidden($field);
    }

    $edit->assertFormFieldDoesNotExist('personality_type');
});

it('shows a knowledge store its welcome, topic messages and payment instructions', function () {
    $edit = sfvEdit(makeStore(['conversation_mode' => Store::MODE_KNOWLEDGE]));

    foreach ([...SFV_SHARED, ...SFV_KNOWLEDGE_ONLY] as $field) {
        $edit->assertFormFieldVisible($field);
    }

    $edit->assertFormFieldDoesNotExist('personality_type');
});

it('shows and hides the knowledge settings as the mode changes', function () {
    sfvEdit(makeStore(['conversation_mode' => Store::MODE_SALES]))
        ->assertFormFieldHidden('welcome_message')
        ->fillForm(['conversation_mode' => Store::MODE_KNOWLEDGE])
        ->assertFormFieldVisible('welcome_message')
        ->assertFormFieldVisible('payment_instructions')
        ->fillForm(['conversation_mode' => Store::MODE_SALES])
        ->assertFormFieldHidden('welcome_message')
        ->assertFormFieldHidden('payment_instructions');
});

it('keeps the stored values of the hidden fields when a sales store is saved', function () {
    $store = makeStore([
        'conversation_mode' => Store::MODE_SALES, 'personality_type' => 'vendedor',
        'payment_instructions' => 'NEQUI', 'welcome_message' => 'HOLA', 'topic_prompt_message' => 'TEMA', 'topic_unavailable_message' => 'SIN-TEMA',
    ]);

    sfvEdit($store)->fillForm(['alert_phone' => '573009998877'])->call('save')->assertHasNoFormErrors();

    $store->refresh();

    expect($store->alert_phone)->toBe('573009998877')
        ->and($store->personality_type)->toBe('vendedor')
        ->and($store->payment_instructions)->toBe('NEQUI')
        ->and($store->welcome_message)->toBe('HOLA')
        ->and($store->topic_prompt_message)->toBe('TEMA')
        ->and($store->topic_unavailable_message)->toBe('SIN-TEMA');
});

it('applies the same rules when creating a store, which no longer needs a personality', function () {
    $create = Livewire::actingAs($this->admin)->test(CreateStore::class)
        ->assertFormFieldDoesNotExist('personality_type')
        ->assertFormFieldHidden('welcome_message')
        ->fillForm(['conversation_mode' => Store::MODE_KNOWLEDGE])
        ->assertFormFieldVisible('welcome_message')
        ->assertFormFieldVisible('payment_instructions');

    $create->fillForm([
        'name' => 'Tienda nueva', 'system_prompt' => 'Eres el asistente.', 'ai_provider' => 'openai', 'ai_model' => config('ai.models.openai')[0],
        'ai_api_key' => 'sk-'.str_repeat('a', 30), 'wa_phone_number_id' => '900000001', 'wa_access_token' => 'token', 'wa_verify_token' => 'verify',
        'welcome_message' => 'BIENVENIDA',
    ])->call('create')->assertHasNoFormErrors();

    $store = Store::where('name', 'Tienda nueva')->sole();

    expect($store->conversation_mode)->toBe(Store::MODE_KNOWLEDGE)
        ->and($store->welcome_message)->toBe('BIENVENIDA')
        ->and($store->personality_type)->toBeNull();
});

it('shows the personality nowhere: not in the list, the store page nor the wizard', function () {
    $store = makeStore(['personality_type' => 'vendedor']);

    Livewire::actingAs($this->admin)->test(ListStores::class)->assertTableColumnDoesNotExist('personality_type');

    $this->actingAs($this->admin)->get(ViewStore::getUrl(['record' => $store]))->assertOk()->assertDontSee('Personality type');

    sfvEdit($store)->assertDontSee('personalidad elegida');

    expect($store->refresh()->personality_type)->toBe('vendedor');
});
