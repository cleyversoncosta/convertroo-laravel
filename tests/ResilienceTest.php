<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Tests;

use Cleyverson\Convertroo\ConvertrooClient;
use Cleyverson\Convertroo\Exceptions\ConvertrooException;
use Cleyverson\Convertroo\Facades\Convertroo;
use Cleyverson\Convertroo\Jobs\AddContactJob;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;

class ResilienceTest extends TestCase
{
    private function fakeImport(): void
    {
        Http::fake(['*' => fn (Request $request) => Http::response([
            'import_id' => 'run-1',
            'results' => array_map(
                fn ($index) => ['index' => $index, 'id' => 'lead-' . $index, 'status' => 'created'],
                array_keys($request['contacts']),
            ),
        ])]);
    }

    public function test_a_missing_tracking_table_does_not_break_or_repeat_a_send(): void
    {
        Log::spy();
        $this->reconfigure([]);
        $this->fakeImport();
        Schema::drop('convertroo_contacts');

        $this->assertSame('lead-0', Convertroo::addContact('alex@example.com'));
        $this->assertSame('lead-0', Convertroo::force()->addContact('alex@example.com'));

        Http::assertSentCount(2);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'tracking is unavailable'));
    }

    public function test_an_unexpected_response_throws_a_convertroo_exception(): void
    {
        foreach ([['import_id' => 'run-1', 'results' => []], '<html>ok</html>', ['results' => ['nope']]] as $index => $body) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*' => Http::response($body)]);
            $this->reconfigure([]);

            try {
                Convertroo::addContact("user{$index}@example.com");
                $this->fail('Expected an exception.');
            } catch (ConvertrooException $exception) {
                $this->assertStringContainsString('unexpected response', $exception->getMessage());
                $this->assertFalse($exception->retryable());
            }
        }

        $this->assertSame(0, DB::table('convertroo_contacts')->count());
    }

    public function test_a_failed_request_keeps_the_result_of_earlier_ones(): void
    {
        $requests = 0;

        Http::fake(['*' => function (Request $request) use (&$requests) {
            return ++$requests > 1
                ? Http::response([], 401)
                : Http::response(['import_id' => 'run-1', 'results' => array_map(
                    fn ($index) => ['index' => $index, 'id' => 'lead-' . $index, 'status' => 'created'],
                    array_keys($request['contacts']),
                )]);
        }]);

        try {
            Convertroo::addContacts(array_map(fn ($i) => "user{$i}@example.com", range(0, 149)));
            $this->fail('Expected an exception.');
        } catch (ConvertrooException $exception) {
            $this->assertSame(401, $exception->status);
            $this->assertSame(100, $exception->partial?->createdCount());
            $this->assertSame(['run-1'], $exception->partial->importIds);
        }

        $this->assertSame(100, DB::table('convertroo_contacts')->count());
    }

    public function test_a_lazy_input_is_read_in_slices_and_requests_stay_full(): void
    {
        $this->fakeImport();
        Convertroo::addContacts(array_map(fn ($i) => "user{$i}@example.com", range(0, 1099, 2)));
        Http::assertSentCount(6); // 550 contacts

        $read = 0;
        $contacts = LazyCollection::make(function () use (&$read) {
            foreach (range(0, 1099) as $i) {
                $read++;
                yield "user{$i}@example.com";
            }
        });

        $result = Convertroo::addContacts($contacts);

        // The 550 new contacts span three lookups but still go out 100 per request.
        Http::assertSentCount(12);
        $sizes = Http::recorded()->map(fn ($pair) => count($pair[0]['contacts']))->slice(6)->values()->all();
        $this->assertSame([100, 100, 100, 100, 100, 50], $sizes);

        $this->assertSame(1100, $read);
        $this->assertSame(550, $result->skippedCount());
        $this->assertSame(550, $result->createdCount());
        $this->assertSame(range(0, 1099), array_column($result->rows, 'index'));
        $this->assertSame('skipped', $result->rows[0]['status']);
        $this->assertSame('created', $result->rows[1]['status']);
    }

    public function test_another_workspace_does_not_see_contacts_as_synced(): void
    {
        $this->fakeImport();

        Convertroo::addContact('alex@example.com');
        Convertroo::addContact('alex@example.com');
        Http::assertSentCount(1);

        $this->reconfigure(['convertroo.key' => 'other-workspace-key']);
        Convertroo::addContact('alex@example.com');
        Http::assertSentCount(2);
    }

    public function test_the_upgrade_migration_removes_plain_addresses_only(): void
    {
        $this->fakeImport();
        Convertroo::addContact('alex@example.com');
        DB::table('convertroo_contacts')->insert([
            'email' => 'old@example.com', 'fields_hash' => 'x', 'lists' => '[]', 'tags' => '[]', 'synced_at' => now(),
        ]);

        (require __DIR__ . '/../database/migrations/2026_12_08_000001_forget_plain_convertroo_contact_emails.php')->up();

        $this->assertSame(1, DB::table('convertroo_contacts')->count());
        Convertroo::addContact('alex@example.com');
        Http::assertSentCount(1);
    }

    public function test_the_retry_delay_backs_off_and_follows_retry_after(): void
    {
        $this->reconfigure(['convertroo.retry_delay_ms' => 500, 'convertroo.retry_max_delay_ms' => 5000]);
        $client = $this->app->make(ConvertrooClient::class);
        $limited = fn (array $headers) => new RequestException(new Response(new Psr7Response(429, $headers)));

        $this->assertSame(500, $client->retryDelay(1));
        $this->assertSame(1000, $client->retryDelay(2));
        $this->assertSame(2000, $client->retryDelay(3, new ConnectionException('down')));
        $this->assertSame(5000, $client->retryDelay(9));
        $this->assertSame(3000, $client->retryDelay(1, $limited(['Retry-After' => '3'])));
        $this->assertSame(500, $client->retryDelay(1, $limited(['Retry-After' => '0'])));
        $this->assertSame(5000, $client->retryDelay(1, $limited(['Retry-After' => '120'])));
        $this->assertSame(500, $client->retryDelay(1, $limited(['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT'])));
        $this->assertSame(500, $client->retryDelay(1, $limited([])));
    }

    public function test_rate_limits_are_retried(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('', 429, ['Retry-After' => '0'])
            ->push(['import_id' => 'run-1', 'results' => [['index' => 0, 'id' => 'lead-0', 'status' => 'created']]]),
        ]);

        $this->assertSame('lead-0', Convertroo::addContact('alex@example.com'));
        Http::assertSentCount(2);
    }

    public function test_only_some_failures_are_worth_retrying(): void
    {
        $this->assertTrue((new ConvertrooException('x', 429))->retryable());
        $this->assertTrue((new ConvertrooException('x', 503))->retryable());
        $this->assertTrue((new ConvertrooException('x', previous: new \RuntimeException('down')))->retryable());
        $this->assertFalse((new ConvertrooException('x', 401))->retryable());
        $this->assertFalse((new ConvertrooException('x', 422))->retryable());
        $this->assertFalse((new ConvertrooException('not configured'))->retryable());
    }

    public function test_the_job_fails_at_once_on_a_bad_key_but_rethrows_a_server_error(): void
    {
        Event::fake([JobFailed::class]);
        Http::fake(['*' => Http::response('', 401)]);

        AddContactJob::dispatchSync('alex@example.com'); // no exception: the job marked itself failed

        Event::assertDispatched(JobFailed::class, fn (JobFailed $event) => $event->exception instanceof ConvertrooException
            && $event->exception->status === 401);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('', 503)]);
        $this->reconfigure([]);

        $this->expectException(ConvertrooException::class);
        AddContactJob::dispatchSync('alex@example.com'); // thrown, so a real queue would retry it
    }

    public function test_force_is_carried_into_the_queued_job(): void
    {
        Queue::fake();

        Convertroo::queue('alex@example.com');
        Convertroo::force()->queue('alex@example.com');

        Queue::assertPushed(AddContactJob::class, fn (AddContactJob $job) => $job->force === false);
        Queue::assertPushed(AddContactJob::class, fn (AddContactJob $job) => $job->force === true);

        $this->fakeImport();
        $client = $this->app->make(ConvertrooClient::class);
        (new AddContactJob('alex@example.com'))->handle($client);
        (new AddContactJob('alex@example.com'))->handle($client);
        Http::assertSentCount(1);

        (new AddContactJob('alex@example.com', force: true))->handle($client);
        Http::assertSentCount(2);
    }

    private function reconfigure(array $config): void
    {
        config($config);
        $this->app->forgetInstance(ConvertrooClient::class);
        Convertroo::clearResolvedInstances();
    }
}
