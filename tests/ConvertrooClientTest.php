<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Tests;

use Cleyverson\Convertroo\Exceptions\ContactRejectedException;
use Cleyverson\Convertroo\Exceptions\ConvertrooException;
use Cleyverson\Convertroo\Facades\Convertroo;
use Cleyverson\Convertroo\Jobs\AddContactJob;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class ConvertrooClientTest extends TestCase
{
    private const LIST_ID = '0b6f1c1e-8f0a-4b7e-9d53-2a4d6f1c9e10';

    private const IMPORT_URL = 'https://convertroo.test/api/v1/contacts/import';

    private function fakeImport(): void
    {
        Http::fake([
            'convertroo.test/api/v1/contacts/import-options' => Http::response([
                'lists' => [['id' => self::LIST_ID, 'name' => 'Newsletter']],
                'segments' => [], 'fields' => [], 'tags' => [],
            ]),
            'convertroo.test/api/v1/contacts/import' => fn (Request $request) => Http::response([
                'import_id' => 'run-1',
                'results' => array_map(
                    fn ($index) => ['index' => $index, 'id' => 'lead-' . $index, 'status' => 'created'],
                    array_keys($request['contacts']),
                ),
                'failed' => 0,
            ]),
        ]);
    }

    public function test_it_sends_email_name_list_and_tags(): void
    {
        $this->fakeImport();

        $id = Convertroo::addContact('alex@example.com', 'Alex Smith', self::LIST_ID, ['Customers', ' vip ', 'customers']);

        $this->assertSame('lead-0', $id);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::IMPORT_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-key')
            && $request->hasHeader('Accept', 'application/json')
            && $request->data() === [
                'list_id' => self::LIST_ID,
                'tags' => ['customers', 'vip'],
                'contacts' => [['email' => 'alex@example.com', 'name' => 'Alex Smith', 'confirmed' => false]],
            ]);
    }

    public function test_list_and_tags_are_omitted_when_not_given(): void
    {
        $this->fakeImport();

        Convertroo::addContact('alex@example.com');

        Http::assertSent(fn (Request $request) => $request->data() === [
            'contacts' => [['email' => 'alex@example.com', 'confirmed' => false]],
        ]);
    }

    public function test_a_list_name_is_resolved_to_its_id_once(): void
    {
        $this->fakeImport();

        Convertroo::addContact('a@example.com', list: 'newsletter');
        Convertroo::addContact('b@example.com', list: 'Newsletter');

        Http::assertSentCount(3); // one options lookup + two imports
        Http::assertSent(fn (Request $request) => $request->url() === self::IMPORT_URL
            && $request['list_id'] === self::LIST_ID);
    }

    public function test_an_unknown_list_name_throws_without_importing(): void
    {
        $this->fakeImport();

        try {
            Convertroo::addContact('a@example.com', list: 'Nope');
            $this->fail('Expected an exception.');
        } catch (ConvertrooException $exception) {
            $this->assertStringContainsString('[Nope]', $exception->getMessage());
        }

        Http::assertNotSent(fn (Request $request) => $request->url() === self::IMPORT_URL);
    }

    public function test_config_defaults_apply_and_merge_with_call_arguments(): void
    {
        $this->fakeImport();
        config(['convertroo.list' => self::LIST_ID, 'convertroo.tags' => ['app-users'], 'convertroo.confirmed' => true]);
        $this->app->forgetInstance(\Cleyverson\Convertroo\ConvertrooClient::class);
        Convertroo::clearResolvedInstances();

        Convertroo::addContact('alex@example.com', tags: ['vip'], extra: ['phone' => '+15550000000']);

        Http::assertSent(fn (Request $request) => $request->data() === [
            'list_id' => self::LIST_ID,
            'tags' => ['app-users', 'vip'],
            'contacts' => [['email' => 'alex@example.com', 'phone' => '+15550000000', 'confirmed' => true]],
        ]);
    }

    public function test_a_rejected_contact_throws_with_the_errors(): void
    {
        Http::fake(['*' => Http::response([
            'import_id' => 'run-1',
            'results' => [['index' => 0, 'status' => 'failed', 'errors' => ['email' => ['The email is invalid.']]]],
            'failed' => 1,
        ])]);

        try {
            Convertroo::addContact('not-an-email');
            $this->fail('Expected an exception.');
        } catch (ContactRejectedException $exception) {
            $this->assertSame('not-an-email', $exception->email);
            $this->assertSame(['email' => ['The email is invalid.']], $exception->errors);
            $this->assertStringContainsString('The email is invalid.', $exception->getMessage());
        }
    }

    public function test_large_batches_are_chunked_and_indexes_stay_global(): void
    {
        $this->fakeImport();

        $emails = array_map(fn ($i) => "user{$i}@example.com", range(0, 249));

        $result = Convertroo::addContacts($emails, tags: ['bulk']);

        Http::assertSentCount(3);
        $this->assertSame(250, $result->createdCount());
        $this->assertFalse($result->hasFailures());
        $this->assertSame(range(0, 249), array_column($result->rows, 'index'));
        $this->assertSame(['run-1', 'run-1', 'run-1'], $result->importIds);
    }

    public function test_batch_failures_are_reported_not_thrown(): void
    {
        Http::fake(['*' => Http::response([
            'import_id' => 'run-1',
            'results' => [
                ['index' => 0, 'id' => 'lead-0', 'status' => 'updated'],
                ['index' => 1, 'status' => 'failed', 'errors' => ['email' => ['Invalid.']]],
            ],
            'failed' => 1,
        ])]);

        $result = Convertroo::addContacts([['email' => 'a@example.com', 'name' => 'A'], 'bad']);

        $this->assertSame(1, $result->updatedCount());
        $this->assertSame(1, $result->failedCount());
        $this->assertSame(1, $result->failures()[0]['index']);
    }

    public function test_an_empty_batch_sends_nothing(): void
    {
        Http::fake();

        $this->assertSame([], Convertroo::addContacts([])->rows);
        Http::assertNothingSent();
    }

    public function test_http_errors_become_exceptions_without_retrying_client_errors(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        try {
            Convertroo::addContact('alex@example.com');
            $this->fail('Expected an exception.');
        } catch (ConvertrooException $exception) {
            $this->assertSame(401, $exception->status);
            $this->assertNotInstanceOf(ContactRejectedException::class, $exception);
        }

        Http::assertSentCount(1);
    }

    public function test_server_errors_are_retried(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('', 503)
            ->push(['import_id' => 'run-1', 'results' => [['index' => 0, 'id' => 'lead-0', 'status' => 'created']], 'failed' => 0]),
        ]);

        $this->assertSame('lead-0', Convertroo::addContact('alex@example.com'));
        Http::assertSentCount(2);
    }

    public function test_a_persistent_server_error_throws_after_retries(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        try {
            Convertroo::addContact('alex@example.com');
            $this->fail('Expected an exception.');
        } catch (ConvertrooException $exception) {
            $this->assertSame(500, $exception->status);
        }

        Http::assertSentCount(2);
    }

    public function test_a_missing_api_key_throws_before_any_request(): void
    {
        Http::fake();
        config(['convertroo.key' => null]);
        $this->app->forgetInstance(\Cleyverson\Convertroo\ConvertrooClient::class);
        Convertroo::clearResolvedInstances();

        $this->expectException(ConvertrooException::class);
        $this->expectExceptionMessage('not configured');

        try {
            Convertroo::addContact('alex@example.com');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_queue_dispatches_a_job_that_adds_the_contact(): void
    {
        Queue::fake();

        Convertroo::queue('alex@example.com', 'Alex', 'Newsletter', ['vip']);

        Queue::assertPushed(AddContactJob::class, fn (AddContactJob $job) => $job->email === 'alex@example.com'
            && $job->name === 'Alex' && $job->list === 'Newsletter' && $job->tags === ['vip']);

        $this->fakeImport();
        (new AddContactJob('alex@example.com', 'Alex', 'Newsletter', ['vip']))->handle($this->app->make(\Cleyverson\Convertroo\ConvertrooClient::class));

        Http::assertSent(fn (Request $request) => $request->url() === self::IMPORT_URL
            && $request['list_id'] === self::LIST_ID
            && $request['tags'] === ['vip']
            && $request['contacts'][0]['name'] === 'Alex');
    }
}
