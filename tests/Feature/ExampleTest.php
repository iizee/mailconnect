<?php

test('the application returns a successful response', function () {
    $response = $this->withoutVite()->get('/');

    $response->assertOk()
        ->assertSeeText('Administrator sign-in')
        ->assertSee('name="email"', false)
        ->assertSee('name="password"', false)
        ->assertSee('name="_token"', false)
        ->assertSee('data-pending-submit', false)
        ->assertSeeText('Signing in…');
});
