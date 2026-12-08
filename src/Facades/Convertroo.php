<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Facades;

use Cleyverson\Convertroo\ConvertrooClient;
use Illuminate\Support\Facades\Facade;

/**
 * @method static string addContact(string $email, ?string $name = null, ?string $list = null, array $tags = [], array $extra = [])
 * @method static \Cleyverson\Convertroo\ImportResult addContacts(iterable $contacts, ?string $list = null, array $tags = [])
 * @method static \Illuminate\Foundation\Bus\PendingDispatch queue(string $email, ?string $name = null, ?string $list = null, array $tags = [], array $extra = [])
 * @method static \Cleyverson\Convertroo\ConvertrooClient force()
 * @method static void forget(?string $email = null)
 * @method static array options()
 * @method static array lists()
 * @method static string resolveListId(string $list)
 *
 * @see ConvertrooClient
 */
class Convertroo extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ConvertrooClient::class;
    }
}
