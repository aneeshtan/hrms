<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Letters;
use App\Models\AuditLog;
use App\Models\HrLetter;
use App\Models\User;
use App\Security\PublicDomain;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** The public page where an outsider checks an HR letter's code: on the public domain only. */
class LetterCheckPageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PUBLIC = 'https://my.example.test';

    private HrLetter $letter;

    protected function setUp(): void
    {
        parent::setUp();

        $hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->letter = app(Letters::class)->issue(
            HrLetter::factory()->create(['user_id' => $person->id, 'type' => 'salary_certificate', 'addressed_to' => 'Emirates NBD']),
            'Their total monthly salary is USD 4,000.',
            $hr,
        );
    }

    public function test_without_a_public_domain_the_page_does_not_exist_and_letters_send_people_to_hr(): void
    {
        $this->get('/letter-check')->assertNotFound();
        $this->get('/letter-check/'.$this->letter->code)->assertNotFound();

        $html = view('hr.letter', ['letter' => $this->letter, 'paragraphs' => ['x'], 'address' => 'Dubai', 'checkAddress' => null])->render();
        $this->assertStringContainsString('give this code to the Human Resources department', $html);
        $this->assertStringStartsWith('%PDF', app(Letters::class)->pdf($this->letter));
    }

    public function test_the_page_answers_only_on_the_public_domain_and_shows_no_letter_text(): void
    {
        config(['services.public_site.url' => self::PUBLIC]);
        $code = $this->letter->code;

        // The staff address never shows it: the visitor is sent on to the public domain.
        $this->get('/letter-check/'.$code)->assertRedirect(self::PUBLIC.'/letter-check/'.$code);

        $this->get(self::PUBLIC.'/letter-check')->assertOk()
            ->assertSee('Enter the verification code')
            ->assertSee('action="'.self::PUBLIC.'/letter-check"', false)
            ->assertDontSee('localhost')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        // By path, or typed into the form with dashes and in lower case.
        foreach (['/letter-check/'.$code, '/letter-check?code='.strtolower(implode('-', str_split($code, 4)))] as $address) {
            $this->get(self::PUBLIC.$address)->assertOk()
                ->assertSee('This letter is genuine.')
                ->assertSee('Salary Certificate')
                ->assertSee('Issued to Sami Staff')
                ->assertSee('Reference '.$this->letter->reference)
                ->assertSee('Addressed to Emirates NBD')
                ->assertDontSee('4,000')
                ->assertDontSee('Hana HR');
        }

        $this->assertSame(2, AuditLog::query()->where('action', 'hr_letter_checked')->where('entity_id', $this->letter->id)->count());

        $this->get(self::PUBLIC.'/letter-check/ABCDEFGHJKLM')->assertOk()->assertSee('We have no letter with that code.')->assertDontSee('Sami Staff');
        $this->get(self::PUBLIC.'/letter-check/short')->assertNotFound();

        // A letter that was asked for but never issued has no code to match, and the staff pages stay off this address.
        $this->get(self::PUBLIC.'/letter-check?code=REQUESTED')->assertSee('We have no letter with that code.');
        $this->get(self::PUBLIC.'/hr')->assertNotFound();
        $this->get(self::PUBLIC.'/hr/letters/'.$this->letter->id.'/download')->assertNotFound();
    }

    public function test_an_issued_letter_prints_the_public_address_to_check_it_at(): void
    {
        config(['services.public_site.url' => self::PUBLIC]);

        $html = view('hr.letter', [
            'letter' => $this->letter, 'paragraphs' => ['x'], 'address' => 'Dubai',
            'checkAddress' => preg_replace('#^https://#', '', PublicDomain::url('letter-check.show')),
        ])->render();

        $this->assertStringContainsString('enter this code at my.example.test/letter-check.', $html);
        $this->assertStringNotContainsString('localhost', $html);
        $this->assertStringStartsWith('%PDF', app(Letters::class)->pdf($this->letter));
    }
}
