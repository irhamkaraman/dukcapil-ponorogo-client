<?php

use App\Models\AutoReplyConfig;
use App\Models\User;
use App\Models\WhatsAppAllowList;

beforeEach(function () {
    config(['services.n8n.webhook_secret' => 'test-n8n-secret']);
});

test('waha check-allow rejects requests without valid secret', function () {
    $this->postJson('/api/waha/check-allow', [
        'phone_number' => '628123456789',
        'message' => 'Halo',
    ])->assertStatus(401);
});

test('unknown sender is stored as pending and denied reply', function () {
    $response = $this->withHeaders([
        'X-Api-Key' => 'test-n8n-secret',
    ])->postJson('/api/waha/check-allow', [
        'phone_number' => '081234567890',
        'push_name' => 'Warga Test',
        'message' => 'Halo admin',
        'session' => 'session_01m3m75agyzc09kj5kt54pwzgd',
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'allowed' => false,
            'status' => 'pending',
            'is_new' => true,
            'phone_number' => '6281234567890',
            'reply' => null,
        ]);

    $this->assertDatabaseHas('whatsapp_allow_lists', [
        'phone_number' => '6281234567890',
        'push_name' => 'Warga Test',
        'status' => 'pending',
    ]);
});

test('admin can approve pending number and allowed sender receives bot reply', function () {
    $admin = User::factory()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);

    $entry = WhatsAppAllowList::create([
        'phone_number' => '6281234567890',
        'push_name' => 'Warga Test',
        'status' => 'pending',
    ]);

    AutoReplyConfig::create([
        'trigger' => 'halo',
        'response' => 'Halo! Selamat datang di layanan DUKCAPIL Ponorogo.',
        'is_active' => true,
        'priority' => 10,
        'case_sensitive' => false,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.allow-list.approve', $entry))
        ->assertRedirect();

    $entry->refresh();
    expect($entry->status)->toBe('allow');

    $response = $this->withHeaders([
        'X-Api-Key' => 'test-n8n-secret',
    ])->postJson('/api/waha/check-allow', [
        'phone_number' => '6281234567890@c.us',
        'message' => 'halo',
        'message_id' => 'msg-allow-1',
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'allowed' => true,
            'status' => 'allow',
            'phone_number' => '6281234567890',
            'reply' => 'Halo! Selamat datang di layanan DUKCAPIL Ponorogo.',
        ]);

    $this->assertDatabaseHas('conversation_logs', [
        'message_id' => 'msg-allow-1',
        'direction' => 'incoming',
    ]);
});

test('blocked sender is denied even after sending new messages', function () {
    $admin = User::factory()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);

    $entry = WhatsAppAllowList::create([
        'phone_number' => '628999888777',
        'status' => 'allow',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.allow-list.block', $entry))
        ->assertRedirect();

    $this->withHeaders([
        'X-Api-Key' => 'test-n8n-secret',
    ])->postJson('/api/waha/check-allow', [
        'phone_number' => '628999888777',
        'message' => 'test',
    ])->assertStatus(200)
        ->assertJson([
            'allowed' => false,
            'status' => 'blocked',
            'reply' => null,
        ]);
});

test('duplicate message_id or immediate burst is blocked by anti-spam cache guard', function () {
    WhatsAppAllowList::create([
        'phone_number' => '628555444333',
        'status' => 'allow',
    ]);

    $this->withHeaders(['X-Api-Key' => 'test-n8n-secret'])
        ->postJson('/api/waha/check-allow', [
            'phone_number' => '628555444333',
            'message' => 'halo',
            'message_id' => 'dup-msg-1',
        ])->assertStatus(200)->assertJson(['allowed' => true]);

    $this->withHeaders(['X-Api-Key' => 'test-n8n-secret'])
        ->postJson('/api/waha/check-allow', [
            'phone_number' => '628555444333',
            'message' => 'halo',
            'message_id' => 'dup-msg-1',
        ])->assertStatus(200)->assertJson(['allowed' => false, 'status' => 'duplicate', 'reply' => null]);

    $this->withHeaders(['X-Api-Key' => 'test-n8n-secret'])
        ->postJson('/api/waha/check-allow', [
            'phone_number' => '628555444333',
            'message' => 'spam cepat',
            'message_id' => 'dup-msg-2',
        ])->assertStatus(200)->assertJson(['allowed' => false, 'status' => 'rate_limited', 'reply' => null]);
});
