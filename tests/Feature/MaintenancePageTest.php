<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MaintenancePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // the flag stays in this process: the default driver writes a file that would close the local copy
        config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
        $this->app->maintenanceMode()->activate(['retry' => 60, 'status' => 503]);
    }

    public function test_visitors_see_the_maintenance_page_with_the_logo_and_programs_still_get_json(): void
    {
        $this->get('/login')->assertStatus(503)->assertHeader('Retry-After', 60)
            ->assertSee('الموقع تحت الصيانة مؤقتاً')->assertSee('class="logo"', false)->assertDontSee('Service Unavailable');
        $this->getJson('/api/v1/students')->assertStatus(503)->assertJsonStructure(['message']);
    }

    public function test_the_page_opens_even_when_the_settings_cannot_be_read(): void
    {
        Schema::drop('administrative_settings');

        $this->get('/')->assertStatus(503)->assertSee('الموقع تحت الصيانة مؤقتاً')->assertSee('/images/logo.png', false);
    }
}
