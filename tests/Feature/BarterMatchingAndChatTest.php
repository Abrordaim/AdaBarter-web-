<?php

use App\Models\Category;
use App\Models\Chat;
use App\Models\Item;
use App\Models\Offer;
use App\Models\User;

beforeEach(function () {
    $this->category = Category::create([
        'name' => 'Elektronik & Gadget',
        'slug' => 'gadget',
        'icon' => 'smartphone',
    ]);

    $this->userA = User::factory()->create([
        'name' => 'Ahmad Penawar',
        'email' => 'ahmad@adabarter.com',
        'free_post_quota' => 3,
        'city' => 'Jakarta Selatan',
    ]);

    $this->userB = User::factory()->create([
        'name' => 'Bambang Pemilik Target',
        'email' => 'bambang@adabarter.com',
        'free_post_quota' => 3,
        'city' => 'Jakarta Timur',
    ]);

    $this->itemA = Item::create([
        'user_id' => $this->userA->id,
        'category_id' => $this->category->id,
        'title' => 'iPhone 11 128GB',
        'description' => 'Mulus pemakaian pribadi',
        'condition' => 'bekas_baik',
        'estimated_price' => 4500000,
        'city' => 'Jakarta Selatan',
        'status' => 'active',
    ]);

    $this->itemB = Item::create([
        'user_id' => $this->userB->id,
        'category_id' => $this->category->id,
        'title' => 'Samsung Galaxy S21 5G',
        'description' => 'Lengkap dus original',
        'condition' => 'bekas_seperti_baru',
        'estimated_price' => 5000000,
        'city' => 'Jakarta Timur',
        'status' => 'active',
    ]);

    $this->tokenA = $this->userA->createToken('testA')->plainTextToken;
    $this->tokenB = $this->userB->createToken('testB')->plainTextToken;
});

test('user can submit a barter proposal with cash supplement', function () {
    $response = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson('/api/offers', [
            'offerer_item_id' => $this->itemA->id,
            'target_item_id' => $this->itemB->id,
            'cash_supplement' => 500000,
            'cash_supplement_by' => 'offerer',
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.cash_supplement', 500000)
        ->assertJsonPath('data.cash_supplement_by', 'offerer');

    $this->assertDatabaseHas('offers', [
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'pending',
        'cash_supplement' => 500000,
        'offerer_approved' => true,
        'target_approved' => false,
    ]);
});

test('user cannot propose barter to own item or duplicate pending offer', function () {
    // Cannot barter with self
    $selfOffer = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson('/api/offers', [
            'offerer_item_id' => $this->itemA->id,
            'target_item_id' => $this->itemA->id,
        ]);

    $selfOffer->assertStatus(422);

    // Initial valid offer
    $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson('/api/offers', [
            'offerer_item_id' => $this->itemA->id,
            'target_item_id' => $this->itemB->id,
        ])->assertStatus(201);

    // Duplicate pending offer should fail
    $duplicateOffer = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson('/api/offers', [
            'offerer_item_id' => $this->itemA->id,
            'target_item_id' => $this->itemB->id,
        ]);

    $duplicateOffer->assertStatus(422)
        ->assertJsonPath('success', false);
});

test('target owner accepts offer, transitioning status to matched and initializing chat', function () {
    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'cash_supplement' => 500000,
        'cash_supplement_by' => 'offerer',
        'status' => 'pending',
        'offerer_approved' => true,
        'target_approved' => false,
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$this->tokenB}")
        ->postJson("/api/offers/{$offer->id}/accept");

    $response->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'matched')
        ->assertJsonPath('data.target_approved', true);

    // Verify system chat initialized
    $this->assertDatabaseHas('chats', [
        'offer_id' => $offer->id,
        'type' => 'system',
    ]);
});

test('matched users can exchange chat messages and mark them read', function () {
    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'matched',
        'offerer_approved' => true,
        'target_approved' => true,
        'matched_at' => now(),
    ]);

    // Offerer A sends message
    $sendA = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson("/api/offers/{$offer->id}/chats", [
            'message' => 'Halo Mas Bambang, bisa COD besok sore di Mall Gandaria City?',
        ]);

    $sendA->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.message', 'Halo Mas Bambang, bisa COD besok sore di Mall Gandaria City?');

    // Flush auth cache before switching to user B
    auth()->forgetGuards();

    // Target B fetches messages (which marks A's message as read)
    $getMessagesB = $this->withHeader('Authorization', "Bearer {$this->tokenB}")
        ->getJson("/api/offers/{$offer->id}/chats");

    $getMessagesB->assertStatus(200)
        ->assertJsonPath('success', true);

    $chat = Chat::where('offer_id', $offer->id)
        ->where('sender_id', $this->userA->id)
        ->first();
    expect($chat->read_at)->not->toBeNull();

    // Flush auth cache before testing intruder
    auth()->forgetGuards();

    // Unauthorized user C cannot access chat room
    $userC = User::factory()->create(['email' => 'candra@adabarter.com']);
    $tokenC = $userC->createToken('testC')->plainTextToken;

    $intruderChat = $this->withHeader('Authorization', "Bearer {$tokenC}")
        ->getJson("/api/offers/{$offer->id}/chats");

    $intruderChat->assertStatus(403);
});

test('completing barter changes offer status to completed and marks both items traded', function () {
    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'matched',
        'offerer_approved' => true,
        'target_approved' => true,
        'matched_at' => now(),
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson("/api/offers/{$offer->id}/complete");

    $response->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'completed');

    expect($this->itemA->fresh()->status)->toBe('traded');
    expect($this->itemB->fresh()->status)->toBe('traded');

    $this->assertDatabaseHas('chats', [
        'offer_id' => $offer->id,
        'type' => 'system',
    ]);
});

test('target owner can reject pending offer', function () {
    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'pending',
        'offerer_approved' => true,
        'target_approved' => false,
    ]);

    $rejectResponse = $this->withHeader('Authorization', "Bearer {$this->tokenB}")
        ->postJson("/api/offers/{$offer->id}/reject", [
            'reason' => 'Kurang cocok dengan tipe iPhone 11',
        ]);

    $rejectResponse->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'rejected');

    expect($offer->fresh()->rejection_reason)->toBe('Kurang cocok dengan tipe iPhone 11');
});

test('offerer can cancel pending offer', function () {
    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'pending',
        'offerer_approved' => true,
        'target_approved' => false,
    ]);

    $cancelResponse = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson("/api/offers/{$offer->id}/cancel");

    $cancelResponse->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'cancelled');

    expect($offer->fresh()->status)->toBe('cancelled');
});

test('either participant can cancel matched offer when escrow is in WAITING_PAYMENT', function () {
    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'matched',
        'offerer_approved' => true,
        'target_approved' => true,
        'payment_method' => 'gateway',
        'price_difference' => 2000000,
        'payer_id' => $this->userA->id,
        'receiver_id' => $this->userB->id,
        'escrow_status' => \App\Enums\EscrowStatus::WAITING_PAYMENT,
    ]);

    // Target user (userB) can cancel the matched offer
    $cancelResponse = $this->withHeader('Authorization', "Bearer {$this->tokenB}")
        ->postJson("/api/offers/{$offer->id}/cancel");

    $cancelResponse->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'cancelled');

    $freshOffer = $offer->fresh();
    expect($freshOffer->status)->toBe('cancelled')
        ->and($freshOffer->escrow_status)->toBe(\App\Enums\EscrowStatus::EXPIRED);

    // Check system message in chat
    expect(\App\Models\Chat::where('offer_id', $offer->id)->count())->toBeGreaterThan(0);
});

test('stranger cannot cancel matched offer', function () {
    $stranger = User::create([
        'name' => 'Stranger User',
        'email' => 'stranger@example.com',
        'password' => bcrypt('password123'),
        'remaining_post_quota' => 3,
    ]);
    $strangerToken = $stranger->createToken('auth')->plainTextToken;

    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'matched',
        'offerer_approved' => true,
        'target_approved' => true,
        'payment_method' => 'gateway',
        'price_difference' => 2000000,
        'payer_id' => $this->userA->id,
        'receiver_id' => $this->userB->id,
        'escrow_status' => \App\Enums\EscrowStatus::WAITING_PAYMENT,
    ]);

    $cancelResponse = $this->withHeader('Authorization', "Bearer {$strangerToken}")
        ->postJson("/api/offers/{$offer->id}/cancel");

    $cancelResponse->assertStatus(403);
});

test('cannot cancel matched offer when escrow has already been paid', function () {
    $offer = Offer::create([
        'offerer_user_id' => $this->userA->id,
        'target_user_id' => $this->userB->id,
        'offerer_item_id' => $this->itemA->id,
        'target_item_id' => $this->itemB->id,
        'status' => 'matched',
        'offerer_approved' => true,
        'target_approved' => true,
        'payment_method' => 'gateway',
        'price_difference' => 2000000,
        'payer_id' => $this->userA->id,
        'receiver_id' => $this->userB->id,
        'escrow_status' => \App\Enums\EscrowStatus::HELD,
        'handover_code' => '123456',
    ]);

    $cancelResponse = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson("/api/offers/{$offer->id}/cancel");

    $cancelResponse->assertStatus(400);
});

test('user can submit multi-item barter proposal with automatic price calculation', function () {

    // User A creates second item (e.g. AirPods Rp 1.000.000)
    $itemA2 = Item::create([
        'user_id' => $this->userA->id,
        'category_id' => $this->category->id,
        'title' => 'AirPods Pro Gen 2',
        'description' => 'Original iBox',
        'condition' => 'bekas_seperti_baru',
        'estimated_price' => 1000000,
        'city' => 'Jakarta Selatan',
        'status' => 'active',
    ]);

    // Total A = itemA (4.500.000) + itemA2 (1.000.000) = 5.500.000
    // Target B = itemB (5.000.000)
    // Diff = 500.000, payer = target_owner
    $response = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson('/api/offers', [
            'offerer_item_ids' => [$this->itemA->id, $itemA2->id],
            'target_item_id' => $this->itemB->id,
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.cash_supplement', 500000)
        ->assertJsonPath('data.cash_supplement_by', 'target_owner')
        ->assertJsonPath('data.total_offerer_estimated_price', 5500000);

    expect($response->json('data.offerer_items'))->toHaveCount(2);

    $offerId = $response->json('data.id');
    $this->assertDatabaseHas('offer_items', [
        'offer_id' => $offerId,
        'item_id' => $this->itemA->id,
        'role' => 'offerer',
    ]);
    $this->assertDatabaseHas('offer_items', [
        'offer_id' => $offerId,
        'item_id' => $itemA2->id,
        'role' => 'offerer',
    ]);

    // Target owner accepts
    auth()->forgetGuards();
    $this->withHeader('Authorization', "Bearer {$this->tokenB}")
        ->postJson("/api/offers/{$offerId}/accept")
        ->assertStatus(200);

    // Complete offer -> both offerer items and target item become 'traded'
    auth()->forgetGuards();
    $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson("/api/offers/{$offerId}/complete")
        ->assertStatus(200);

    expect($this->itemA->fresh()->status)->toBe('traded');
    expect($itemA2->fresh()->status)->toBe('traded');
    expect($this->itemB->fresh()->status)->toBe('traded');
});

test('multi-item barter fails if any offered item belongs to someone else', function () {
    $otherUser = User::factory()->create();
    $otherItem = Item::create([
        'user_id' => $otherUser->id,
        'category_id' => $this->category->id,
        'title' => 'Barang Orang Lain',
        'description' => 'Test',
        'condition' => 'bekas_baik',
        'estimated_price' => 500000,
        'city' => 'Jakarta',
        'status' => 'active',
    ]);

    $response = $this->withHeader('Authorization', "Bearer {$this->tokenA}")
        ->postJson('/api/offers', [
            'offerer_item_ids' => [$this->itemA->id, $otherItem->id],
            'target_item_id' => $this->itemB->id,
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['offerer_item_ids']);
});

test('when target owner is payer, payment method is chosen by target owner on accept', function () {
    // itemA (offerer): 5.000.000, itemB (target): 4.500.000 -> target owner must pay 500.000
    // Swap prices to make userB (target owner) the payer
    $this->itemA->update(['estimated_price' => 6000000]);
    $this->itemB->update(['estimated_price' => 4500000]);

    // Offerer creates offer
    $resCreate = $this->withToken($this->tokenA)
        ->postJson('/api/offers', [
            'offerer_item_id' => $this->itemA->id,
            'target_item_id' => $this->itemB->id,
        ]);

    $resCreate->assertStatus(201);
    $offerId = $resCreate->json('data.id');

    // Verify initial payment_method is null or pending because target owner is the payer
    $offer = Offer::find($offerId);
    expect($offer->payer_id)->toBe($this->userB->id)
        ->and($offer->payment_method)->toBeNull();

    // Target owner accepts with 'gateway'
    $this->flushHeaders();
    auth()->forgetGuards();
    $resAccept = $this->withToken($this->tokenB)
        ->postJson("/api/offers/{$offerId}/accept", [
            'payment_method' => 'gateway',
        ]);

    $resAccept->assertStatus(200)
        ->assertJsonPath('data.payment_method', 'gateway')
        ->assertJsonPath('data.escrow_status', 'WAITING_PAYMENT');

    expect($offer->fresh()->payment_method)->toBe('gateway')
        ->and($offer->fresh()->escrow_status->value ?? $offer->fresh()->escrow_status)->toBe('WAITING_PAYMENT');
});

test('when target owner is payer and chooses cod on accept, payment_method is cod and no escrow', function () {
    $this->itemA->update(['estimated_price' => 6000000]);
    $this->itemB->update(['estimated_price' => 4500000]);

    $resCreate = $this->withToken($this->tokenA)
        ->postJson('/api/offers', [
            'offerer_item_id' => $this->itemA->id,
            'target_item_id' => $this->itemB->id,
        ]);

    $resCreate->assertStatus(201);
    $offerId = $resCreate->json('data.id');

    // Target owner accepts with 'cod'
    $this->flushHeaders();
    auth()->forgetGuards();
    $resAccept = $this->withToken($this->tokenB)
        ->postJson("/api/offers/{$offerId}/accept", [
            'payment_method' => 'cod',
        ]);

    $resAccept->assertStatus(200)
        ->assertJsonPath('data.payment_method', 'cod')
        ->assertJsonPath('data.escrow_status', null);

    expect(Offer::find($offerId)->payment_method)->toBe('cod')
        ->and(Offer::find($offerId)->escrow_status)->toBeNull();
});
