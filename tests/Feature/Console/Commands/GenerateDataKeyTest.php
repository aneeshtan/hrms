<?php

namespace Tests\Feature\Console\Commands;

use Tests\TestCase;

class GenerateDataKeyTest extends TestCase
{
    public function test_prints_a_key_entry_for_the_given_identifier(): void
    {
        $command = $this->artisan('hr:data-key:generate', ['id' => '2026a']);

        $command->expectsOutputToContain('2026a:base64:')->assertSuccessful();
    }

    public function test_rejects_an_identifier_with_unsupported_characters(): void
    {
        $command = $this->artisan('hr:data-key:generate', ['id' => 'bad id']);

        $command->expectsOutput('The key id may only contain letters, digits, dashes and underscores (max 32).')->assertFailed();
    }
}
