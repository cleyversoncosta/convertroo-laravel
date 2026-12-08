<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Tests;

use Cleyverson\Convertroo\ConvertrooClient;
use Cleyverson\Convertroo\Facades\Convertroo;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TrackingTest extends TestCase
{
    private const LIST_ID = '0b6f1c1e-8f0a-4b7e-9d53-2a4d6f1c9e10';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => fn (Request $request) => str_ends_with($request->url(), '/import-options')
            ? Http::response(['lists' => [['id' => self::LIST_ID, 'name' => 'Newsletter']]])
            : Http::response([
            'import_id' => 'run-1',
            'results' => array_map(
                fn ($index, $contact) => str_contains($contact['email'], '@')
                    ? ['index' => $index, 'id' => 'lead-' . $contact['email'], 'status' => 'created']
                    : ['index' => $index, 'status' => 'failed', 'errors' => ['email' => ['Invalid.']]],
                array_keys($request['contacts']),
                $request['contacts'],
            ),
            'failed' => 0,
        ])]);
    }

    public function test_an_unchanged_contact_is_sent_only_once(): void
    {
        $first = Convertroo::addContact('Alex@Example.com', 'Alex', self::LIST_ID, ['vip']);
        $second = Convertroo::addContact(' alex@example.com ', 'Alex', self::LIST_ID, ['VIP']);

        $this->assertSame('lead-Alex@Example.com', $first);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('convertroo_contacts')->count());
    }

    public function test_an_unchanged_contact_with_a_list_name_makes_no_request_in_a_new_process(): void
    {
        Convertroo::addContact('alex@example.com', 'Alex', 'Newsletter');
        Http::assertSentCount(2); // list lookup + import

        $this->reconfigure([]); // a fresh client, as in the next web request
        Convertroo::addContact('alex@example.com', 'Alex', 'Newsletter');
        Http::assertSentCount(2);
    }

    public function test_a_changed_name_is_sent_again(): void
    {
        Convertroo::addContact('alex@example.com', 'Alex');
        Convertroo::addContact('alex@example.com', 'Alex Smith');
        Convertroo::addContact('alex@example.com', 'Alex Smith');

        Http::assertSentCount(2);
    }

    public function test_a_new_tag_or_list_is_sent_but_earlier_ones_are_remembered(): void
    {
        Convertroo::addContact('alex@example.com', 'Alex', null, ['signup']);
        Convertroo::addContact('alex@example.com', 'Alex', null, ['customer']);
        Convertroo::addContact('alex@example.com', 'Alex', self::LIST_ID, ['customer']);
        Http::assertSentCount(3);

        // Everything below is already in Convertroo: tags and lists are additive.
        Convertroo::addContact('alex@example.com', 'Alex', null, ['signup']);
        Convertroo::addContact('alex@example.com', 'Alex', self::LIST_ID, ['signup', 'customer']);
        Convertroo::addContact('alex@example.com', 'Alex');
        Http::assertSentCount(3);
    }

    public function test_a_batch_sends_only_new_and_changed_contacts(): void
    {
        Convertroo::addContacts([
            ['email' => 'a@example.com', 'name' => 'A'],
            ['email' => 'b@example.com', 'name' => 'B'],
        ], tags: ['users']);

        $result = Convertroo::addContacts([
            ['email' => 'a@example.com', 'name' => 'A'],
            ['email' => 'b@example.com', 'name' => 'B changed'],
            ['email' => 'c@example.com', 'name' => 'C'],
        ], tags: ['users']);

        $this->assertSame(1, $result->skippedCount());
        $this->assertSame(2, $result->createdCount());
        $this->assertSame([0, 1, 2], array_column($result->rows, 'index'));
        $this->assertSame(['skipped', 'created', 'created'], array_column($result->rows, 'status'));
        $this->assertSame('lead-a@example.com', $result->rows[0]['id']);

        $requests = Http::recorded()->map(fn ($pair) => array_column($pair[0]['contacts'], 'email'))->all();
        $this->assertSame([['a@example.com', 'b@example.com'], ['b@example.com', 'c@example.com']], $requests);
    }

    public function test_nothing_is_requested_when_the_whole_batch_is_unchanged(): void
    {
        Convertroo::addContacts(['a@example.com', 'b@example.com']);
        $result = Convertroo::addContacts(['a@example.com', 'b@example.com']);

        Http::assertSentCount(1);
        $this->assertSame(2, $result->skippedCount());
    }

    public function test_a_rejected_contact_is_not_remembered(): void
    {
        Convertroo::addContacts(['bad', 'ok@example.com']);
        Convertroo::addContacts(['bad', 'ok@example.com']);

        // Only the accepted contact is remembered, and as a hash: the address is not stored.
        $stored = DB::table('convertroo_contacts')->pluck('email')->all();
        $this->assertCount(1, $stored);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored[0]);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => array_column($request['contacts'], 'email') === ['bad']);
    }

    public function test_force_and_forget_send_again(): void
    {
        Convertroo::addContact('alex@example.com');
        Convertroo::force()->addContact('alex@example.com');
        Http::assertSentCount(2);

        Convertroo::addContact('alex@example.com');
        Http::assertSentCount(2);

        Convertroo::forget('Alex@example.com');
        Convertroo::addContact('alex@example.com');
        Http::assertSentCount(3);
    }

    public function test_an_old_sync_is_repeated_when_resend_after_days_is_set(): void
    {
        $this->reconfigure(['convertroo.track.resend_after_days' => 30]);

        Convertroo::addContact('alex@example.com');

        Carbon::setTestNow(Carbon::now()->addDays(29));
        Convertroo::addContact('alex@example.com');
        Http::assertSentCount(1);

        Carbon::setTestNow(Carbon::now()->addDays(2));
        Convertroo::addContact('alex@example.com');
        Http::assertSentCount(2);

        Carbon::setTestNow();
    }

    public function test_tracking_can_be_disabled(): void
    {
        $this->reconfigure(['convertroo.track.enabled' => false]);

        Convertroo::addContact('alex@example.com');
        Convertroo::addContact('alex@example.com');

        Http::assertSentCount(2);
        $this->assertSame(0, DB::table('convertroo_contacts')->count());
    }

    private function reconfigure(array $config): void
    {
        config($config);
        $this->app->forgetInstance(ConvertrooClient::class);
        Convertroo::clearResolvedInstances();
    }
}
