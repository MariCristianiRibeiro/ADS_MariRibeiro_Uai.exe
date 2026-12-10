<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('new user registers as participant pending financial setup', function () {
    $this->post('/register', [
        'name' => 'Maria Participante',
        'email' => 'maria@empresa.com',
        'password' => 'Senha@123',
        'password_confirmation' => 'Senha@123',
    ])->assertRedirect('/dashboard');

    $this->assertDatabaseHas('users', [
        'email' => 'maria@empresa.com',
        'role' => 'participant',
        'status' => 'pending_finance',
    ]);
});

it('new access user appears in participants with its responsible supervisor', function () {
    $admin = createAdminUser(['status' => 'active']);
    $manager = User::factory()->create([
        'name' => 'Ana Gestora',
        'role' => 'manager',
        'status' => 'active',
    ]);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'João Acesso',
            'email' => 'joao.acesso@example.com',
            'password' => 'Senha@123',
            'status' => 'active',
            'role' => 'participant',
            'supervisor_ids' => [$manager->id],
        ])
        ->assertRedirect(route('users.index'));

    $user = User::where('email', 'joao.acesso@example.com')->firstOrFail();

    $this->assertDatabaseHas('participants', [
        'user_id' => $user->id,
        'member_user_id' => $user->id,
        'name' => 'João Acesso',
        'email' => 'joao.acesso@example.com',
        'status' => 'active',
        'role' => 'participant',
    ]);
    expect($user->supervisors()->whereKey($manager->id)->exists())->toBeTrue();

    $this->actingAs($admin)
        ->get(route('participants.index'))
        ->assertOk()
        ->assertSee('João Acesso')
        ->assertSee('Ana Gestora');
});

it('allows a coordinator to report to a commercial director', function () {
    $admin = createAdminUser(['status' => 'active']);
    $director = User::factory()->create([
        'name' => 'Marina Diretora Comercial',
        'role' => 'director_commercial',
        'status' => 'active',
    ]);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => 'Joana Coordenadora',
            'email' => 'joana.coordenadora@example.com',
            'password' => 'Senha@123',
            'status' => 'active',
            'role' => 'manager',
            'supervisor_ids' => [$director->id],
        ])
        ->assertRedirect(route('users.index'));

    $coordinator = User::where('email', 'joana.coordenadora@example.com')->firstOrFail();
    expect($coordinator->supervisors()->whereKey($director->id)->exists())->toBeTrue();
});

it('only administrators can access user management', function () {
    $admin = createAdminUser(['status' => 'active']);
    $participant = User::factory()->create(['role' => 'participant', 'status' => 'pending_finance']);

    $this->actingAs($participant)
        ->get('/users')
        ->assertForbidden();

    $this->actingAs($admin)
        ->get('/users')
        ->assertOk();
});

it('administrators can search and filter users', function () {
    $admin = createAdminUser(['status' => 'active']);
    User::factory()->create([
        'name' => 'Maria Participante',
        'email' => 'maria@example.com',
        'role' => 'participant',
        'status' => 'pending_finance',
    ]);
    User::factory()->create([
        'name' => 'Carlos Administrador',
        'email' => 'carlos@example.com',
        'role' => 'admin',
        'status' => 'active',
    ]);

    $this->actingAs($admin)
        ->get('/users?search=Maria&status=pending_finance&role=participant')
        ->assertOk()
        ->assertSee('Maria Participante')
        ->assertDontSee('Carlos Administrador');
});

it('user can update user status from management screen', function () {
    $admin = createAdminUser(['status' => 'active']);
    $user = User::factory()->create(['name' => 'Joao', 'email' => 'joao@example.com', 'role' => 'participant', 'status' => 'pending_finance']);

    $this->actingAs($admin)
        ->put('/users/'.$user->id, [
            'name' => 'Joao Atualizado',
            'email' => 'joao@example.com',
            'status' => 'active',
            'role' => 'participant',
            'hourly_rate' => '150.00',
            'salary' => '7500.00',
        ])
        ->assertRedirect('/users');

    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'name' => 'Joao Atualizado',
        'status' => 'active',
        'role' => 'participant',
    ]);

    $this->assertDatabaseMissing('users', [
        'id' => $user->id,
        'salary' => '7500.00',
    ]);
});
