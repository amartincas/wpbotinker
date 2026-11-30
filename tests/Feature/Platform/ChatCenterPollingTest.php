<?php

/*
 * The chat center polls twice: the open chat every 3 seconds
 * (getMessageStatuses) and the conversation list every 10 seconds. The
 * 3-second tick refreshes only the open chat (its new messages and their
 * statuses), never the whole conversation list, and always within the
 * conversation's store.
 */

use App\Livewire\WhatsAppChatCenter;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

const CCP_PHONE = '573005556677';

const CCP_OTHER_PHONE = '573008889900';

beforeEach(function () {
    fakeExternalApis();
    $this->store = makeStore(['name' => 'Tienda Propia']);
    $this->otherStore = makeStore(['name' => 'Tienda Ajena']);
    $this->operator = User::factory()->create(['store_id' => $this->store->id, 'is_super_admin' => false]);
});

function ccpMessage(int $storeId, string $phone, string $role, string $content, ?string $status = null): WhatsAppMessage
{
    $message = WhatsAppMessage::create(['store_id' => $storeId, 'customer_phone' => $phone, 'role' => $role, 'content' => $content]);

    if ($status !== null) {
        $message->update(['wamid' => 'wamid.'.$message->id, 'status' => $status, 'status_updated_at' => now()]);
    }

    return $message;
}

/** @return list<string> the SQL the callback ran */
function ccpQueries(callable $callback): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $callback();

    return $queries;
}

it('loads the conversation list on opening', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Hola');
    ccpMessage($this->store->id, CCP_OTHER_PHONE, 'user', 'Buenas');

    Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->assertSee(CCP_PHONE)
        ->assertSee(CCP_OTHER_PHONE);
});

it('opens a conversation and switches to another one', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Mensaje del primero');
    ccpMessage($this->store->id, CCP_OTHER_PHONE, 'user', 'Mensaje del segundo');

    Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE)
        ->assertSee('Mensaje del primero')
        ->assertDontSee('Mensaje del segundo')
        ->call('selectConversation', CCP_OTHER_PHONE)
        ->assertSee('Mensaje del segundo')
        ->assertDontSee('Mensaje del primero');
});

it('shows a new message of the open chat on the 3-second tick', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Hola');

    $chat = Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE);

    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Mensaje nuevo del cliente');

    $chat->call('getMessageStatuses')
        ->assertSee('Mensaje nuevo del cliente')
        ->assertDispatched('scroll-down');
});

it('does not scroll the chat on a tick without new messages', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Hola');

    Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE)
        ->call('getMessageStatuses')
        ->assertNotDispatched('scroll-down');
});

it('moves the open chat to the top of the list when it gets a message between refreshes', function () {
    $this->travelTo(now()->subMinutes(10));
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Hola');
    $this->travelBack();
    ccpMessage($this->store->id, CCP_OTHER_PHONE, 'user', 'Buenas');

    $chat = Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE);

    expect(collect($chat->get('conversations'))->pluck('customer_phone')->all())->toBe([CCP_OTHER_PHONE, CCP_PHONE]);

    $this->travel(1)->minutes();
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Sigo aquí');
    $chat->call('getMessageStatuses');

    expect(collect($chat->get('conversations'))->pluck('customer_phone')->all())->toBe([CCP_PHONE, CCP_OTHER_PHONE]);
});

it('shows the sending, delivery and read status as it changes', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Hola');
    $reply = ccpMessage($this->store->id, CCP_PHONE, 'assistant', 'Respuesta', 'sent');

    $chat = Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE)
        ->assertSeeHtml('title="Enviado"');

    $reply->update(['status' => 'delivered']);
    $chat->call('getMessageStatuses')->assertSeeHtml('title="Entregado"');

    $reply->update(['status' => 'read']);
    $chat->call('getMessageStatuses')->assertSeeHtml('title="Leído"');
});

it('keeps the list that the 10-second poll refreshes', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Hola');

    $chat = Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE);

    ccpMessage($this->store->id, CCP_OTHER_PHONE, 'user', 'Cliente nuevo');

    $chat->call('$refresh')->assertSee(CCP_OTHER_PHONE)->assertSee(CCP_PHONE);
});

it('never shows another store messages or statuses with the same phone', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Mensaje de mi tienda');
    $foreign = ccpMessage($this->otherStore->id, CCP_PHONE, 'assistant', 'Mensaje de la otra tienda', 'read');

    $chat = Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE)
        ->call('getMessageStatuses')
        ->assertSee('Mensaje de mi tienda')
        ->assertDontSee('Mensaje de la otra tienda');

    expect($chat->get('messageStatuses'))->not->toHaveKey($foreign->id);
});

it('does not reload the conversation list on the 3-second tick', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Hola');
    ccpMessage($this->store->id, CCP_PHONE, 'assistant', 'Respuesta', 'delivered');
    ccpMessage($this->store->id, CCP_OTHER_PHONE, 'user', 'Buenas');

    $chat = Livewire::actingAs($this->operator)
        ->test(WhatsAppChatCenter::class)
        ->call('selectConversation', CCP_PHONE);

    $tick = ccpQueries(fn () => $chat->call('getMessageStatuses'));
    $list = ccpQueries(fn () => $chat->call('$refresh'));

    // The tick reads only the open chat, of its store; the 10-second poll
    // reads the list and the open chat, once each.
    expect($tick)->toHaveCount(1)
        ->and($tick[0])->toContain('"customer_phone" = ?')->toContain('"store_id" = ?')
        ->and(collect($list)->filter(fn (string $sql) => str_contains(strtolower($sql), 'group by')))->toHaveCount(1)
        ->and($list)->toHaveCount(2);
});

it('lets a super admin without a filter see every store list and open a chat', function () {
    ccpMessage($this->store->id, CCP_PHONE, 'user', 'Mensaje de la tienda propia');
    ccpMessage($this->otherStore->id, CCP_OTHER_PHONE, 'user', 'Mensaje de la tienda ajena');
    $admin = User::factory()->create(['store_id' => null, 'is_super_admin' => true]);

    Livewire::actingAs($admin)
        ->test(WhatsAppChatCenter::class)
        ->assertSee(CCP_PHONE)
        ->assertSee(CCP_OTHER_PHONE)
        ->call('selectConversation', CCP_OTHER_PHONE)
        ->call('getMessageStatuses')
        ->assertSee('Mensaje de la tienda ajena')
        ->assertSet('selectedStoreId', $this->otherStore->id);
});
