<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /**
     * actingAs() setzt den Nutzer ohne Login, also ohne den Passwort-Hash, den
     * AuthenticateSession in der Sitzung abgleicht. Ein zweites actingAs() im
     * selben Test sähe sonst den Hash des ersten Nutzers und würde abgemeldet.
     */
    public function actingAs($user, $guard = null)
    {
        $this->app['session']->forget(['password_hash_web', 'password_hash_customer']);

        return parent::actingAs($user, $guard);
    }
}
