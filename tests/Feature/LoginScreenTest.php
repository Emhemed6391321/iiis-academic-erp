<?php

namespace Tests\Feature;

use Tests\Support\AcademicTestCase;

/** 2.45.3: the login screen plays its entrance on a first visit only; a refused sign-in shows the reason at once. */
class LoginScreenTest extends AcademicTestCase
{
    public function test_the_entrance_plays_on_a_first_visit_and_not_after_a_refused_sign_in(): void
    {
        $this->get('/login')->assertOk()->assertSee('<body class="intro">', false)->assertDontSee('role="alert"', false);

        $this->from('/login')->followingRedirects()->post('/login', ['email' => 'nobody@example.com', 'password' => 'Wrong-123'])
            ->assertOk()->assertSee('<body class="">', false)->assertSee('role="alert"', false)->assertSee('value="nobody@example.com"', false);
    }
}
