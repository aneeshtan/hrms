<?php

namespace Tests\Feature\Deployment;

use Tests\TestCase;

class MaintenancePageTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->app->maintenanceMode()->deactivate();

        parent::tearDown();
    }

    public function test_maintenance_shows_the_maintenance_page_instead_of_a_blank_error(): void
    {
        $this->app->maintenanceMode()->activate(['retry' => 15]);

        $response = $this->get('/');

        $response->assertStatus(503);
        $response->assertSeeText('Back in a moment');
        $response->assertSeeText('nothing you saved is lost');
    }

    public function test_the_page_renders_on_its_own_so_deploy_can_store_it(): void
    {
        $html = view('errors.503')->render();

        $this->assertStringContainsString('<!doctype html>', $html);
        $this->assertStringNotContainsString('@verbatim', $html);
        $this->assertStringNotContainsString('/build/', $html);
    }
}
