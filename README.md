# traderspost-php-server

**The server of a trading app on [TradersPost](https://traderspost.io), in PHP, for you and your AI coding agent to build on.** The app talks only to
this server. The server holds the connection to TradersPost, decides what the app may do, and runs your own code. It can sleep when nobody uses the app,
or run all day for alerts and strategies.

It uses the package [traderspost-php-relay](https://github.com/TradersPost/traderspost-php-relay) and the [TradersPost PHP SDK](https://github.com/TradersPost/traderspost-php-sdk).

## Start

You need [PHP](https://www.php.net) 8.4 or newer with the extensions `pcntl` and `pgsql`, [Composer](https://getcomposer.org), and [Node](https://nodejs.org) 24 or newer for the app. With the [TradersPost command line](https://github.com/TradersPost/traderspost-cli):

```bash
tp new my-app --server php
```

It makes an app for iPhone, Android, the Mac and the browser in `client/`, and this server in `server/`. They already work together. In `server/`:

```bash
composer install
composer start -- --demo
```

In `client/`, in a terminal of its own:

```bash
npm ci
npm run demo
```

The app opens in your browser, on invented accounts and prices. You need no TradersPost account for it. Choose "Sign in to TradersPost", then "Allow".

## How it works

To the client this server looks like TradersPost: the same sign-in and the same calls. So the client uses the TradersPost SDK as always, with another address.

- **The sign-in** goes from the client to this server, on to TradersPost, and back. The tokens of TradersPost stay here. The client gets a token of this server.
- **Calls** go through this server, which adds the token. It passes on only what `allowed` in [`src/App.php`](src/App.php) lists: everything that reads, and opening the live
  data. **Orders are refused until you add them.** A call is sent once and never repeated.
- **Live prices, orders and positions** go through it too. For each person who uses the app it holds one connection to TradersPost for each kind of data, and
  their devices share it. When it is lost the devices are disconnected as well, so that no app shows old prices as live, and all of them connect again.

## Asleep or always on

**It can sleep, and that is how it starts.** It connects to TradersPost when an app opens live data, and disconnects half a minute after the last device left. Then
nothing is open, and a host that stops idle servers can stop it. The next app that connects wakes it, and nobody signs in again. For that it needs a database, as
below.

**With `ALWAYS_ON=true` your own code runs for everybody who is signed in, with no app open**, and starts by itself after a restart. Use it for alerts and for
strategies on live prices, on a host that never sleeps.

You can run more than one of it behind any load balancer, with the same database and the same `SECRET`. An app can reach any of them, and your own code runs for
each person in one of them. When that one dies, another goes on within two minutes.

## Your own code

It is in [`src/App.php`](src/App.php):

| Function | When it runs |
| -------- | ------------ |
| `start` | When your code begins for a person: their app opened live data, or with `ALWAYS_ON` they signed in or the server started. Subscribe here to orders, positions and prices |
| `happened` | For each thing that happens, in order. `$who->client` is the TradersPost SDK for the person |
| `before` | Before the client changes something, such as an order. Refuse it or change it |
| `hello` | When the client calls `/hello`. Add calls of your own like it |

[`src/Alerts.php`](src/Alerts.php) is an example that tells of every fill, also one that happened during an interruption. It prints them: change `notify` to send them where
you want. What it knows is in memory, so after a restart it starts anew and does not tell of fills from before. Orders and positions are live at brokers that stream them. An account of TradersPost Paper has live prices only.

**The server is one program that keeps running, and your code must not block it.** While `sleep()`, PDO, Eloquent or Guzzle waits, nobody else is served. Use `Amp\delay()` and
the libraries of [Amp](https://amphp.org), such as `amphp/http-client` and `amphp/postgres`. `$who->client` is fine.

What all such servers share is the package [`traderspost/relay`](https://github.com/TradersPost/traderspost-php-relay). You get its fixes with
`composer update traderspost/relay`. It is not on Packagist yet, so `composer.json` says where it is.

## Where sign-ins are kept

Without a setting they are in memory, which is fine on your own computer. With `DATABASE_URL` and `SECRET` they are in PostgreSQL, in a table that the server makes.
They are encrypted with `SECRET` first, so the database alone gives nobody access. Make one with `openssl rand -hex 32`, and keep it out of Git. With another one
people sign in again.

To keep them somewhere else, such as Redis, write the five functions of `Store` for it as [`src/Postgres.php`](src/Postgres.php) does, and add it to the tests in
[`tests/StoreTest.php`](tests/StoreTest.php). You only keep bytes: what is kept, when tokens are renewed and the encryption are not your concern.

## Settings

| Variable | What it is |
| -------- | ---------- |
| `PORT` and `HOST` | Where it listens: 8000, and only on this computer |
| `ADDRESS` | Its public address, such as `https://api.example.com`. People come back to it from TradersPost |
| `CLIENT_ADDRESSES` | Where a sign-in may go back to, with spaces between: `https://app.example.com/ com.example.myapp://signed-in` |
| `DATABASE_URL` and `SECRET` | Where sign-ins are kept, and what encrypts them |
| `ALWAYS_ON` | `true` runs your own code with no app open |
| `TRADERSPOST_BASE_URL` | Another TradersPost server, such as a pretend one |

**The public API is not open to everyone yet.** Until it is, use the invented accounts. The [documentation](https://docs.traderspost.io) has the news.

## Before you give it to others

- Set `ADDRESS` and `CLIENT_ADDRESSES`, and put `ADDRESS` in `client/.env`. When you change `scheme` in the `app.json` of the client, change it in `CLIENT_ADDRESSES` too.
- Serve it over HTTPS, and limit how often one address may call it.
- Set `DATABASE_URL` and `SECRET`. Without them everybody signs in again after each restart.
- Run `php bin/server.php` all the time, as a program of its own. PHP-FPM cannot run it.
- Install the PHP extension `ev`, `uv` or `event`. Without one it takes 300 connections from devices at a time. Leave Xdebug out, as it makes the server slow.
- Everybody with a TradersPost account can sign in. Say in your code who may, if that is not what you want.

## License

[Apache 2.0](LICENSE)
