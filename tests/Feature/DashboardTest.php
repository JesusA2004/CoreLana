<?php

use App\Models\User;

test('guests are redirected to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

test('dashboard lleva al tablero de inicio', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertRedirect('/inicio');
});
