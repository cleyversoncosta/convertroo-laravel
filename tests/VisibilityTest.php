<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Tests;

use Cleyverson\Convertroo\ConvertrooClient;
use Cleyverson\Convertroo\Events\ContactRejected;
use Cleyverson\Convertroo\Events\ContactSkipped;
use Cleyverson\Convertroo\Events\ContactSynced;
use Cleyverson\Convertroo\Exceptions\ConvertrooException;
use Cleyverson\Convertroo\Facades\Convertroo;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VisibilityTest extends TestCase
{
    private const LIST_ID = '0b6f1c1e-8f0a-4b7e-9d53-2a4d6f1c9e10';

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        Http::fake(['*' => fn (Request $request) => Http::response([
            'import_id' => 'run-1',
            'results' => array_map(
                fn ($index, $contact) => str_contains($contact['email'], '@')
                    ? ['index' => $index, 'id' => 'lead-' . $index, 'status' => $contact['email'] === 'old@example.com' ? 'updated' : 'created']
                    : ['index' => $index, 'status' => 'failed', 'errors' => ['email' => ['Invalid.']]],
                array_keys($request['contacts']),
                $request['contacts'],
            ),
            'failed' => 0,
        ])]);
    }

    public function test_an_event_is_fired_for_each_outcome(): void
    {
        Convertroo::addContacts(['new@example.com', 'old@example.com', 'bad'], self::LIST_ID, ['vip']);

        Event::assertDispatched(ContactSynced::class, fn (ContactSynced $event) => $event->email === 'new@example.com'
            && $event->created && $event->contactId === 'lead-0' && $event->listId === self::LIST_ID && $event->tags === ['vip']);
        Event::assertDispatched(ContactSynced::class, fn (ContactSynced $event) => $event->email === 'old@example.com' && ! $event->created);
        Event::assertDispatched(ContactRejected::class, fn (ContactRejected $event) => $event->email === 'bad'
            && $event->errors === ['email' => ['Invalid.']]);
        Event::assertNotDispatched(ContactSkipped::class);

        Convertroo::addContacts(['new@example.com'], self::LIST_ID, ['vip']);

        Event::assertDispatchedTimes(ContactSynced::class, 2);
        Event::assertDispatched(ContactSkipped::class, fn (ContactSkipped $event) => $event->email === 'new@example.com'
            && $event->contactId === 'lead-0');
    }

    public function test_outcomes_are_logged(): void
    {
        Log::spy();
        $this->freshClient();

        Convertroo::addContacts(['new@example.com', 'bad'], tags: ['vip']);
        Convertroo::addContacts(['new@example.com'], tags: ['vip']);

        Log::shouldHaveReceived('warning')->with('Convertroo rejected a contact.', ['email' => 'bad', 'errors' => ['email' => ['Invalid.']]])->once();
        Log::shouldHaveReceived('log')->with('info', 'Convertroo contacts sent.', ['created' => 1, 'failed' => 1, 'tags' => ['vip'], 'import_id' => 'run-1'])->once();
        Log::shouldHaveReceived('log')->with('debug', 'Convertroo contacts unchanged, not sent.', ['skipped' => 1, 'tags' => ['vip']])->once();
    }

    public function test_failed_requests_are_logged(): void
    {
        Log::spy();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('', 401)]);
        $this->freshClient();

        try {
            Convertroo::addContact('alex@example.com');
            $this->fail('Expected an exception.');
        } catch (ConvertrooException) {
        }

        Log::shouldHaveReceived('error')->with('Convertroo rejected the API key.', ['status' => 401, 'path' => 'contacts/import'])->once();
    }

    public function test_logging_can_be_disabled(): void
    {
        Log::spy();
        config(['convertroo.log.enabled' => false]);
        $this->freshClient();

        Convertroo::addContacts(['new@example.com', 'bad']);

        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('log');
    }

    private function freshClient(): void
    {
        $this->app->forgetInstance(ConvertrooClient::class);
        Convertroo::clearResolvedInstances();
    }
}
