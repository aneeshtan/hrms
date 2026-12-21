<?php

namespace Tests\Feature\Hr;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class MoneyFieldsTest extends TestCase
{
    public function test_only_the_listed_money_fields_lose_their_thousands_separators(): void
    {
        Route::middleware('hr.money')->post('/_money-fields-test', fn (Request $request) => $request->all());

        $this->post('/_money-fields-test', [
            'basic' => '12,500.00',
            'lines' => ['gratuity' => ['amount' => '-1,250.50']],
            'others' => [['amount' => '$ 3,000']],
            'countries' => 'AE,SA',
            'note' => '1,250',
            '_money' => ['basic', 'lines[gratuity][amount]', 'others[0][amount]'],
        ])->assertOk()->assertExactJson([
            'basic' => '12500.00',
            'lines' => ['gratuity' => ['amount' => '-1250.50']],
            'others' => [['amount' => '3000']],
            'countries' => 'AE,SA',
            'note' => '1,250',
        ]);
    }

    public function test_the_money_box_shows_the_amount_with_separators_and_lists_itself(): void
    {
        $html = (string) $this->blade('<x-hr.money-input name="rates[1][2][per_diem]" :value="1234.5" currency="AED" negative required />');

        $this->assertStringContainsString('value="1,234.50"', $html);
        $this->assertStringContainsString('inputmode="decimal"', $html);
        $this->assertStringContainsString('data-money-negative', $html);
        $this->assertStringContainsString('required', $html);
        $this->assertStringContainsString('>AED<', $html);
        $this->assertStringContainsString('name="_money[]" value="rates[1][2][per_diem]"', $html);
    }
}
