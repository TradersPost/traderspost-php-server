<?php

declare(strict_types=1);

namespace App;

/** What the environment says. */
final readonly class Settings
{
    /** Where a sign-in may go back to: the client of this app, in a browser on this computer and on a phone. The last is the `scheme` in its app.json. */
    private const string CLIENT_ADDRESSES = 'http://localhost/ http://127.0.0.1/ com.example.traderspostphpserver://signed-in';

    /**
     * @param string       $listen   the address and port of this computer
     * @param list<string> $clientAddresses
     * @param string       $database without one sign-ins are in memory, and gone when the server stops
     */
    public function __construct(
        public string $listen,
        public string $api,
        public string $address,
        public array $clientAddresses,
        #[\SensitiveParameter] public string $database = '',
        #[\SensitiveParameter] public string $secret = '',
        public bool $alwaysOn = false,
    ) {
    }

    /** @param bool $demo with the pretend TradersPost server that `npm run demo` of the client starts */
    public static function fromEnvironment(bool $demo): self
    {
        $port = getenv('PORT') ?: '8000';

        return new self(
            listen: (getenv('HOST') ?: '127.0.0.1') . ':' . $port,
            api: getenv('TRADERSPOST_BASE_URL') ?: ($demo ? 'http://127.0.0.1:8898' : 'https://api.traderspost.io'),
            address: getenv('ADDRESS') ?: 'http://127.0.0.1:' . $port,
            clientAddresses: preg_split('/\s+/', getenv('CLIENT_ADDRESSES') ?: self::CLIENT_ADDRESSES, flags: PREG_SPLIT_NO_EMPTY) ?: [],
            database: getenv('DATABASE_URL') ?: '',
            secret: getenv('SECRET') ?: '',
            alwaysOn: getenv('ALWAYS_ON') === 'true',
        );
    }
}
