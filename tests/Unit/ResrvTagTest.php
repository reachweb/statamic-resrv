<?php

namespace Reach\StatamicResrv\Tests\Unit;

use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Livewire\Livewire;
use Reach\StatamicResrv\Enums\ReservationStatus;
use Reach\StatamicResrv\Livewire\AvailabilitySearch;
use Reach\StatamicResrv\Models\Customer;
use Reach\StatamicResrv\Models\Entry as ResrvEntry;
use Reach\StatamicResrv\Models\Rate;
use Reach\StatamicResrv\Models\Reservation;
use Reach\StatamicResrv\Tags\Resrv;
use Reach\StatamicResrv\Tests\CreatesEntries;
use Reach\StatamicResrv\Tests\TestCase;
use Statamic\Exceptions\NotFoundHttpException;
use Statamic\Facades\Antlers;

class ResrvTagTest extends TestCase
{
    use CreatesEntries;

    protected $entry;

    protected $resrvEntry;

    protected $tag;

    protected function setUp(): void
    {
        parent::setUp();

        // Create an entry and associated resrv entry
        $this->entry = $this->makeStatamicItemWithAvailability();
        $this->resrvEntry = ResrvEntry::whereItemId($this->entry->id());

        // Properly initialize the tag with required Statamic objects
        $this->tag = (new Resrv)
            ->setParser(Antlers::parser())
            ->setContext([]);
        $this->tag->setParameters([]);
    }

    public function test_search_json_html_escapes_session_values()
    {
        // Antlers does not escape tag output, so the JSON itself must be safe to embed.
        session(['resrv-search' => ['dates' => ['date_start' => '</script><script>alert(1)</script>']]]);

        $output = $this->tag->searchJson();

        // No raw angle brackets reach the output. The round-trip below proves they were
        // hex-escaped (\uXXXX), not stripped — so a JS consumer still gets the real value.
        $this->assertStringNotContainsString('<', $output);
        $this->assertStringNotContainsString('>', $output);
        $this->assertEquals('</script><script>alert(1)</script>', json_decode($output, true)['dates']['date_start']);
    }

    public function test_search_json_prints_the_search_the_search_bar_saved()
    {
        // The search bar saves its form object under 'resrv-search'.
        Livewire::test(AvailabilitySearch::class)
            ->set('data.customer.adults', 2)
            ->set('data.quantity', 2)
            ->set('data.dates', [
                'date_start' => '2030-06-01',
                'date_end' => '2030-06-03',
            ]);

        $search = json_decode($this->tag->searchJson(), true);

        $this->assertEquals(['date_start' => '2030-06-01', 'date_end' => '2030-06-03'], $search['dates']);
        $this->assertSame(2, $search['quantity']);
        $this->assertSame(['adults' => 2], $search['customer']);
    }

    public function test_search_json_prints_an_empty_list_without_a_search()
    {
        $this->assertSame('[]', $this->tag->searchJson());
    }

    public function test_reservation_from_uri_returns_404_when_customer_is_null()
    {
        Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::CONFIRMED,
            'reference' => 'TEST01',
            'customer_id' => null,
        ]);

        request()->merge([
            'ref' => 'TEST01',
            'hash' => str_repeat('a', 64),
        ]);

        $this->expectException(NotFoundHttpException::class);
        $this->tag->reservationFromUri();
    }

    public function test_reservation_from_uri_returns_reservation_with_valid_customer()
    {
        $customer = Customer::factory()->create([
            'email' => 'test@example.com',
        ]);

        $reservation = Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::CONFIRMED,
            'reference' => 'TEST02',
            'customer_id' => $customer->id,
        ]);

        request()->merge([
            'ref' => 'TEST02',
            'hash' => $reservation->customerLookupHash(),
        ]);

        $reservation = $this->tag->reservationFromUri();
        $this->assertEquals('TEST02', $reservation->reference);
    }

    public function test_reservation_from_uri_renders_in_antlers()
    {
        $customer = Customer::factory()->create(['email' => 'render@example.com']);
        $rate = Rate::forEntry($this->entry->id())->first();
        $rate->update(['title' => 'Sea View']);

        $reservation = Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::CONFIRMED,
            'reference' => 'RENDER01',
            'customer_id' => $customer->id,
            'rate_id' => $rate->id,
            'price' => '150.50',
        ]);

        // A real page render: the tag is used as a pair and assigned to a variable, which also
        // reaches the reservation's relations.
        $this->withFakeViews();
        $this->viewShouldReturnRaw('layout', '{{ template_content }}');
        $this->viewShouldReturnRaw('default', implode('', [
            '{{ resrv:reservation_from_uri }}[{{ reference }}|{{ price }}|{{ entry:title }}]{{ /resrv:reservation_from_uri }}',
            '{{ booking = {resrv:reservation_from_uri} }}[{{ booking:reference }}|{{ booking:rate:title }}]',
        ]));

        $this->get($this->entry->absoluteUrl().'?ref=RENDER01&hash='.$reservation->customerLookupHash())
            ->assertOk()
            ->assertSee('[RENDER01|150.50|'.$this->entry->get('title').']', false)
            ->assertSee('[RENDER01|Sea View]', false);
    }

    public function test_reservation_from_uri_accepts_reference_longer_than_10_chars()
    {
        $customer = Customer::factory()->create([
            'email' => 'long@example.com',
        ]);

        $longRef = 'ABCDEFGHIJKLMNO';

        $reservation = Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::CONFIRMED,
            'reference' => $longRef,
            'customer_id' => $customer->id,
        ]);

        request()->merge([
            'ref' => $longRef,
            'hash' => $reservation->customerLookupHash(),
        ]);

        $reservation = $this->tag->reservationFromUri();
        $this->assertEquals($longRef, $reservation->reference);
    }

    public function test_reservation_from_uri_resolves_partner_reservation_by_default()
    {
        $customer = Customer::factory()->create([
            'email' => 'partner@example.com',
        ]);

        $reservation = Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::PARTNER,
            'reference' => 'PARTNER01',
            'customer_id' => $customer->id,
        ]);

        request()->merge([
            'ref' => 'PARTNER01',
            'hash' => $reservation->customerLookupHash(),
        ]);

        $reservation = $this->tag->reservationFromUri();
        $this->assertEquals('PARTNER01', $reservation->reference);
        $this->assertEquals(ReservationStatus::PARTNER->value, $reservation->status);
    }

    public function test_reservation_from_uri_statuses_parameter_overrides_default()
    {
        $customer = Customer::factory()->create([
            'email' => 'cancelled@example.com',
        ]);

        $reservation = Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::CANCELLED,
            'reference' => 'CANCEL01',
            'customer_id' => $customer->id,
        ]);

        request()->merge([
            'ref' => 'CANCEL01',
            'hash' => $reservation->customerLookupHash(),
        ]);

        // Cancelled is not in the default lookup statuses.
        try {
            $this->tag->reservationFromUri();
            $this->fail('Expected NotFoundHttpException for a cancelled reservation without a statuses override.');
        } catch (NotFoundHttpException $e) {
            // expected
        }

        // Explicitly requesting cancelled resolves it.
        $this->tag->setParameters(['statuses' => 'confirmed|cancelled']);

        $found = $this->tag->reservationFromUri();
        $this->assertEquals('CANCEL01', $found->reference);
    }

    public function test_reservation_from_uri_statuses_parameter_excludes_default_statuses()
    {
        $customer = Customer::factory()->create([
            'email' => 'partneronly@example.com',
        ]);

        $reservation = Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::CONFIRMED,
            'reference' => 'CONF01',
            'customer_id' => $customer->id,
        ]);

        request()->merge([
            'ref' => 'CONF01',
            'hash' => $reservation->customerLookupHash(),
        ]);

        $this->tag->setParameters(['statuses' => 'partner']);

        $this->expectException(NotFoundHttpException::class);
        $this->tag->reservationFromUri();
    }

    public function test_reservation_from_uri_throws_on_invalid_status_in_parameter()
    {
        request()->merge([
            'ref' => 'TEST03',
            'hash' => str_repeat('a', 64),
        ]);

        $this->tag->setParameters(['statuses' => 'confirmed|not-a-status']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resrv Tag error: Invalid reservation status: not-a-status');

        $this->tag->reservationFromUri();
    }

    public function test_reservation_from_uri_throws_on_empty_status_segment_in_parameter()
    {
        request()->merge([
            'ref' => 'TEST05',
            'hash' => str_repeat('a', 64),
        ]);

        $this->tag->setParameters(['statuses' => 'confirmed|']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resrv Tag error: Empty status segment in statuses parameter: confirmed|');

        $this->tag->reservationFromUri();
    }

    public function test_reservation_from_uri_returns_404_for_wrong_hash()
    {
        $customer = Customer::factory()->create([
            'email' => 'wronghash@example.com',
        ]);

        Reservation::factory()->create([
            'item_id' => $this->entry->id(),
            'status' => ReservationStatus::CONFIRMED,
            'reference' => 'TEST04',
            'customer_id' => $customer->id,
        ]);

        request()->merge([
            'ref' => 'TEST04',
            'hash' => str_repeat('b', 64),
        ]);

        $this->expectException(NotFoundHttpException::class);
        $this->tag->reservationFromUri();
    }

    public function test_reservation_from_uri_returns_404_for_missing_parameters()
    {
        $this->expectException(NotFoundHttpException::class);
        $this->tag->reservationFromUri();
    }

    public function test_cutoff_throws_exception_when_no_entry_id()
    {
        $this->tag->setParameters([]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resrv Tag error: No entry ID provided or could be found in context.');

        $this->tag->cutoff();
    }

    public function test_cutoff_throws_exception_when_entry_not_found()
    {
        $this->tag->setParameters(['entry' => 'non-existent-entry']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resrv Tag error: Entry not found for ID: non-existent-entry');

        $this->tag->cutoff();
    }

    public function test_cutoff_returns_no_rules_when_cutoff_disabled()
    {
        $this->tag->setParameters(['entry' => $this->entry->id()]);

        $result = $this->tag->cutoff();

        $expected = [
            'has_cutoff_rules' => false,
            'starting_time' => null,
            'cutoff_time' => null,
            'cutoff_hours' => null,
            'schedule_name' => null,
        ];

        $this->assertEquals($expected, $result);
    }

    public function test_cutoff_returns_no_rules_when_enabled_but_no_schedule_or_default()
    {
        // Cutoff is enabled for the entry but no schedule matches and no default is configured,
        // so there is no cutoff to report — the tag must not surface a bogus midnight cutoff.
        Config::set('resrv-config.enable_cutoff_rules', true);

        $this->resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => null,
                'default_cutoff_hours' => null,
            ],
        ];
        $this->resrvEntry->save();

        $this->tag->setParameters(['entry' => $this->entry->id()]);

        $result = $this->tag->cutoff();

        $expected = [
            'has_cutoff_rules' => false,
            'starting_time' => null,
            'cutoff_time' => null,
            'cutoff_hours' => null,
            'schedule_name' => null,
        ];

        $this->assertEquals($expected, $result);
    }

    public function test_cutoff_returns_default_schedule_when_enabled()
    {
        // Enable cutoff rules globally
        Config::set('resrv-config.enable_cutoff_rules', true);

        // Set up cutoff rules for the entry
        $this->resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => '16:00',
                'default_cutoff_hours' => 3,
            ],
        ];
        $this->resrvEntry->save();

        $this->tag->setParameters(['entry' => $this->entry->id()]);

        // Mock current time to be 10am
        $this->travelTo(now()->setTime(10, 0, 0));

        $result = $this->tag->cutoff();

        $this->assertTrue($result['has_cutoff_rules']);
        $this->assertEquals('16:00', $result['starting_time']);
        $this->assertEquals('13:00', $result['cutoff_time']); // 16:00 - 3 hours
        $this->assertEquals(3, $result['cutoff_hours']);
        $this->assertEquals('Default Schedule', $result['schedule_name']);
        $this->assertFalse($result['is_past_cutoff']); // 10am is before 1pm cutoff
    }

    public function test_cutoff_detects_past_cutoff_time()
    {
        // Enable cutoff rules globally
        Config::set('resrv-config.enable_cutoff_rules', true);

        // Set up cutoff rules for the entry
        $this->resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => '16:00',
                'default_cutoff_hours' => 3,
            ],
        ];
        $this->resrvEntry->save();

        $this->tag->setParameters(['entry' => $this->entry->id()]);

        // Mock current time to be 2pm (after 1pm cutoff)
        $this->travelTo(now()->setTime(14, 0, 0));

        $result = $this->tag->cutoff();

        $this->assertTrue($result['has_cutoff_rules']);
        $this->assertEquals('16:00', $result['starting_time']);
        $this->assertEquals('13:00', $result['cutoff_time']);
        $this->assertTrue($result['is_past_cutoff']); // 2pm is after 1pm cutoff
    }

    public function test_cutoff_uses_specific_schedule_when_date_matches()
    {
        // Enable cutoff rules globally
        Config::set('resrv-config.enable_cutoff_rules', true);

        $today = now()->format('Y-m-d');
        $tomorrow = now()->addDay()->format('Y-m-d');

        // Set up cutoff rules with a specific schedule for today
        $this->resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => '16:00',
                'default_cutoff_hours' => 3,
                'schedules' => [
                    [
                        'date_start' => $today,
                        'date_end' => $today,
                        'starting_time' => '10:00',
                        'cutoff_hours' => 6,
                        'name' => 'Morning Schedule',
                    ],
                ],
            ],
        ];
        $this->resrvEntry->save();

        // Test with today's date (should use specific schedule)
        $this->tag->setParameters(['entry' => $this->entry->id(), 'date' => $today]);

        $result = $this->tag->cutoff();

        $this->assertTrue($result['has_cutoff_rules']);
        $this->assertEquals('10:00', $result['starting_time']);
        $this->assertEquals('04:00', $result['cutoff_time']); // 10:00 - 6 hours
        $this->assertEquals(6, $result['cutoff_hours']);
        $this->assertEquals('Morning Schedule', $result['schedule_name']);

        // Test with tomorrow's date (should use default schedule)
        $this->tag->setParameters(['entry' => $this->entry->id(), 'date' => $tomorrow]);

        $result = $this->tag->cutoff();

        $this->assertTrue($result['has_cutoff_rules']);
        $this->assertEquals('16:00', $result['starting_time']);
        $this->assertEquals('13:00', $result['cutoff_time']); // 16:00 - 3 hours
        $this->assertEquals(3, $result['cutoff_hours']);
        $this->assertEquals('Default Schedule', $result['schedule_name']);
    }

    public function test_cutoff_uses_entry_from_context_when_no_parameter()
    {
        // Enable cutoff rules globally
        Config::set('resrv-config.enable_cutoff_rules', true);

        // Set up cutoff rules for the entry
        $this->resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => '14:00',
                'default_cutoff_hours' => 2,
            ],
        ];
        $this->resrvEntry->save();

        // Set context with entry ID
        $this->tag->setContext(['id' => $this->entry->id()]);
        $this->tag->setParameters([]);

        $result = $this->tag->cutoff();

        $this->assertTrue($result['has_cutoff_rules']);
        $this->assertEquals('14:00', $result['starting_time']);
        $this->assertEquals('12:00', $result['cutoff_time']); // 14:00 - 2 hours
    }

    public function test_cutoff_includes_cutoff_datetime_in_iso_format()
    {
        // Enable cutoff rules globally
        Config::set('resrv-config.enable_cutoff_rules', true);

        // Set up cutoff rules for the entry
        $this->resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => '16:00',
                'default_cutoff_hours' => 3,
            ],
        ];
        $this->resrvEntry->save();

        $today = now()->format('Y-m-d');
        $this->tag->setParameters(['entry' => $this->entry->id(), 'date' => $today]);

        $result = $this->tag->cutoff();

        $this->assertArrayHasKey('cutoff_datetime', $result);

        // Parse the ISO datetime and verify it's correct
        $cutoffDateTime = Carbon::parse($result['cutoff_datetime']);
        $expectedDateTime = Carbon::parse($today.' 16:00')->subHours(3);

        $this->assertTrue($cutoffDateTime->equalTo($expectedDateTime));
    }

    public function test_cutoff_uses_today_as_default_date()
    {
        // Enable cutoff rules globally
        Config::set('resrv-config.enable_cutoff_rules', true);

        $this->resrvEntry->options = [
            'cutoff_rules' => [
                'enable_cutoff' => true,
                'default_starting_time' => '16:00',
                'default_cutoff_hours' => 3,
            ],
        ];
        $this->resrvEntry->save();

        // Don't provide a date parameter
        $this->tag->setParameters(['entry' => $this->entry->id()]);

        $result = $this->tag->cutoff();

        $this->assertTrue($result['has_cutoff_rules']);

        // Verify the cutoff datetime is for today
        $cutoffDateTime = Carbon::parse($result['cutoff_datetime']);
        $expectedDateTime = Carbon::parse(now()->format('Y-m-d').' 16:00')->subHours(3);

        $this->assertTrue($cutoffDateTime->equalTo($expectedDateTime));
    }

    public function test_cutoff_throws_exception_with_empty_context_and_no_parameter()
    {
        // Make sure both context and parameters are empty
        $this->tag->setContext([]);
        $this->tag->setParameters([]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resrv Tag error: No entry ID provided or could be found in context.');

        $this->tag->cutoff();
    }

    public function test_cutoff_throws_exception_with_null_entry_id_in_context()
    {
        // Set context with null id
        $this->tag->setContext(['id' => null]);
        $this->tag->setParameters([]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resrv Tag error: No entry ID provided or could be found in context.');

        $this->tag->cutoff();
    }

    public function test_cutoff_throws_exception_with_empty_string_entry_id()
    {
        $this->tag->setParameters(['entry' => '']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resrv Tag error: No entry ID provided or could be found in context.');

        $this->tag->cutoff();
    }
}
