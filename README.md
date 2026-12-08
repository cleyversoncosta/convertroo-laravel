# Laravel Convertroo

Add contacts to [Convertroo](https://convertroo.com) from a Laravel application: email, name, list and tags.

Requires PHP 8.2+ and Laravel 10–13.

## Installation

The package is not on Packagist yet, so tell Composer where the git repository is in your app's `composer.json` (a remote URL or a local folder both work):

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/cleyversoncosta/convertroo-laravel" }
]
```

```bash
composer require cleyversoncosta/convertroo-laravel:^0.3
```

Once the package is on Packagist, the `repositories` entry is no longer needed.

```bash
php artisan migrate
```

The service provider and the `Convertroo` facade are auto-discovered. The migration creates the `convertroo_contacts` table used to [avoid resending unchanged contacts](#only-changes-are-sent).

## Configuration

In Convertroo, open **API tokens**, create a key with the `contacts:write` scope and copy it. Then add to `.env`:

```dotenv
CONVERTROO_API_KEY=your-workspace-key
CONVERTROO_URL=https://convertroo.com
CONVERTROO_CONFIRMED=false
```

To change timeouts, retries or the queue, publish the config file:

```bash
php artisan vendor:publish --tag=convertroo-config
```

## Usage

```php
use Cleyverson\Convertroo\Facades\Convertroo;

// Email only
Convertroo::addContact('alex@example.com');

// Email, name, list and tags
$contactId = Convertroo::addContact(
    email: 'alex@example.com',
    name: 'Alex Smith',
    list: 'Newsletter',          // list name or list UUID
    tags: ['customers', 'vip'],
);
```

Existing contacts are updated, never duplicated. Tags and list membership are additive. The list and tags are passed on each call; when `list` is omitted, list membership is left untouched.

### Only changes are sent

The package records, in a local `convertroo_contacts` table, what it last sent for each email. A call makes no request to Convertroo when the contact is already there in the same state:

- the name and other fields are the same as last time,
- the contact was already added to that list, and
- the contact already has every tag in the call.

So it is safe to call `addContact()` on every login or profile save, or to run `addContacts()` over all users on a schedule: only new and changed contacts are sent.

```php
Convertroo::addContact('alex@example.com', 'Alex', 'Newsletter', ['signup']); // sent
Convertroo::addContact('alex@example.com', 'Alex', 'Newsletter', ['signup']); // skipped
Convertroo::addContact('alex@example.com', 'Alex Smith', 'Newsletter');       // sent: name changed
Convertroo::addContact('alex@example.com', 'Alex Smith', tags: ['customer']); // sent: new tag
Convertroo::addContact('alex@example.com', 'Alex Smith', tags: ['signup']);   // skipped: already tagged
```

A skipped `addContact()` still returns the contact id. In a batch, skipped rows have the status `skipped` and are counted by `$result->skippedCount()`.

The table holds a hash of each email, not the address itself, and is tied to `CONVERTROO_URL` and `CONVERTROO_API_KEY`: after changing either (another workspace, a rotated key), every contact is sent once more. If the table is missing or unreachable, a warning is logged and contacts are sent as if tracking were off.

The table only knows what this app sent. If a contact is deleted or edited inside Convertroo, the package does not notice. To send again:

```php
Convertroo::force()->addContact('alex@example.com', 'Alex'); // send even if unchanged
Convertroo::forget('alex@example.com');                      // forget one email
Convertroo::forget();                                        // forget everything
```

Or set `CONVERTROO_RESEND_AFTER_DAYS=30` to resend each unchanged contact once its last sync is older than 30 days. Set `CONVERTROO_TRACK=false` to turn tracking off and send every call.

### In the background

`addContact()` makes an HTTP request. To keep it out of the request cycle (a signup, for example), queue it:

```php
Convertroo::queue('alex@example.com', 'Alex Smith', 'Newsletter', ['customers']);
Convertroo::force()->queue('alex@example.com'); // send even if unchanged
```

The job is retried after a network failure, a rate limit or a server error. It fails at once when a retry cannot help: a rejected contact, a bad key, a missing scope or an unknown list.

### Other contact fields

Pass them as the fifth argument:

```php
Convertroo::addContact('alex@example.com', 'Alex Smith', 'Newsletter', ['vip'], [
    'phone' => '+15550000000',
    'company' => 'Example',
    'attributes' => ['external_id' => '123'], // custom fields must already exist in Convertroo
    'confirmed' => true,
]);
```

Set `confirmed` to `true` only when your app has verified the address and holds permission to subscribe it. Convertroo does not send a confirmation email for imported contacts.

### Many contacts

The list and tags apply to the whole batch. Any number of contacts can be passed; they are sent 100 per request. The input is read 500 contacts at a time, so a lazy collection or `cursor()` keeps memory flat on large tables.

```php
$result = Convertroo::addContacts(
    User::query()->cursor()->map(fn ($user) => ['email' => $user->email, 'name' => $user->name]),
    list: 'Newsletter',
    tags: ['app-users'],
);

$result->createdCount();
$result->updatedCount();
$result->skippedCount(); // unchanged, not sent
$result->failedCount();

foreach ($result->failures() as $row) {
    // $row['index'] is the position in the input, $row['errors'] the reasons
}
```

### Lists

```php
Convertroo::lists();   // [['id' => '...', 'name' => 'Newsletter'], ...]
Convertroo::options(); // lists, segments, custom fields and existing tags
```

## Events and logs

One event is fired per contact:

| Event | When | Properties |
| --- | --- | --- |
| `Events\ContactSynced` | Convertroo accepted the contact | `email`, `contactId`, `created`, `listId`, `tags` |
| `Events\ContactSkipped` | Not sent, nothing changed | `email`, `contactId` |
| `Events\ContactRejected` | Convertroo refused the contact | `email`, `errors` |

```php
use Cleyverson\Convertroo\Events\ContactRejected;

Event::listen(function (ContactRejected $event) {
    // $event->email, $event->errors
});
```

The package also writes to the application log:

| Level | What |
| --- | --- |
| `error` | A request failed (bad key, missing scope, unknown list, network) |
| `warning` | A contact was rejected, with its email and the errors |
| `info` | A batch was sent, with created/updated/failed counts |
| `debug` | A call was skipped entirely because nothing changed |

Set `CONVERTROO_LOG_CHANNEL` to use a specific log channel, or `CONVERTROO_LOG=false` to turn logging off. Only rejected contacts are logged with their email address.

## Errors

| Situation | `addContact()` | `addContacts()` |
| --- | --- | --- |
| Convertroo refuses a contact (invalid email, unknown custom field, quota) | throws `ContactRejectedException` | reported in `$result->failures()` |
| Missing key, bad key (401), missing scope (403), unknown list, network failure, unexpected response | throws `ConvertrooException` | throws `ConvertrooException` |

`ContactRejectedException` extends `ConvertrooException`. Both expose `$status` (HTTP status), `$errors` (validation errors by field) and `retryable()` (whether trying again later can succeed).

Connection errors, HTTP 429 and HTTP 5xx are retried (3 attempts by default) before an exception is thrown. The wait starts at `CONVERTROO_RETRY_DELAY_MS` (500), doubles on each attempt and follows the server's `Retry-After` when that is longer, up to `CONVERTROO_RETRY_MAX_DELAY_MS` (5000).

When `addContacts()` needs several requests and a later one fails, the contacts already sent stay sent. The exception's `$partial` is the `ImportResult` up to that point, and running the call again skips them:

```php
try {
    $result = Convertroo::addContacts($contacts);
} catch (ConvertrooException $exception) {
    $exception->partial?->createdCount();
}
```

```php
use Cleyverson\Convertroo\Exceptions\ConvertrooException;

try {
    Convertroo::addContact($email, $name, 'Newsletter', ['customers']);
} catch (ConvertrooException $exception) {
    report($exception);
}
```

## Testing

In your app's tests, fake the HTTP client or the queue:

```php
Http::fake(['*/api/v1/contacts/import' => Http::response([
    'import_id' => 'run-1',
    'results' => [['index' => 0, 'id' => 'lead-1', 'status' => 'created']],
    'failed' => 0,
])]);
```

To run this package's own tests:

```bash
composer install
composer test
```
