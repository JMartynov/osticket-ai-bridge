# Something does not work

Find what you see, then follow the line. The list of all error codes is in [errors.md](errors.md).

## First two steps

1. Installed with the script? On the server run `sudo php setup.php check`. It names most problems and says what to do.
2. Call `/health` from the computer that uses the plugin:

   ```bash
   curl -i -H "X-API-Key: $KEY" https://helpdesk.example.com/api/ai-bridge/v1/health
   ```

   `"ok": true` means that the plugin, the key and the network are right. Then the problem is somewhere else: see
   [the guide of the connector](https://github.com/JMartynov/adapter-osticket/blob/main/docs/troubleshooting.md).

## No JSON comes back

| You see | Cause | What to do | It works when |
| --- | --- | --- | --- |
| `URL not supported` | The plugin is off, or there is no active instance | Admin Panel > Manage > Plugins: switch on the plugin and exactly one instance | `/health` gives JSON |
| A page of osTicket, or 404 | The web server does not use `api/.htaccess` | Use the long address `/api/http.php/ai-bridge/v1/health`, and give it to the client | The long address gives JSON |
| 401 or 403 without JSON | A proxy, a filter or the web server refuses the call | Look into its log, and allow the address and the header `X-API-Key` | The answer is JSON |
| 500 or an empty page | An error in PHP, often a missing module or a too old version | Look into the [log](#read-the-log). Compare with [what you need](installation.md#what-you-need) | `/health` gives JSON |
| `curl: (60)` or another message about certificates | The certificate of the server is not trusted | Repair the certificate. Do not switch off the check | `curl` without special options works |
| Nothing, until a timeout | A firewall, or a wrong address | Open osTicket in a browser on the same computer | The browser shows osTicket |

## Every call is refused

| You see | Cause | What to do | It works when |
| --- | --- | --- | --- |
| `FORBIDDEN_IP` | Your address is not on the list | Look in the log of the web server for the address that it sees. Add it: `sudo php setup.php allow --allow ADDRESS`, or on the settings page | The code changes or goes away |
| `FORBIDDEN_IP`, although the address is on the list | `TRUSTED_PROXIES` is `*` or a very large network | [Name only the proxy](configuration.md#behind-a-reverse-proxy) | The same |
| `HTTPS_REQUIRED`, although you use `https://` | A proxy handles HTTPS, and osTicket does not know it | [Set `TRUSTED_PROXIES`](configuration.md#behind-a-reverse-proxy) | The same |
| `UNAUTHORIZED` | The key is wrong or was replaced | `sudo php setup.php new-code`, or [change the key](configuration.md#keys) | `/health` names the kind of key in `key` |
| `FEATURE_DISABLED`, also for `/health` | Two instances are active | Delete or switch off one | `/health` gives `"ok": true` |
| `FEATURE_DISABLED`, but `/health` works | No bot account, or it is locked | Admin Panel > Agents: unlock it. Then look at *Bot account* on the settings page | `capabilities.notes` is true |

## It answers, but something is missing

| You see | Cause | What to do |
| --- | --- | --- |
| No tickets, or `NOT_FOUND` for a ticket that exists | The bot account may not see the department | Admin Panel > Agents > the bot > Access |
| `NOT_FOUND` with the number from the screen | The addresses use the id, not the number | [`GET /tickets?number=`](api.md#get-tickets) gives the id |
| A field of the ticket is missing | It is not in *Readable fields* | [Add its name](configuration.md#reading) |
| The search finds nothing | Internal notes, names and attachments are not searched. Words under 3 characters are left out | Look at `ignored_words`. Use the beginning of a longer word |
| No articles for customers | The article or its category is not public | `articles` in `/health` counts both kinds |
| A text ends in the middle | Longer than osTicket can store: the end is lost in osTicket itself | Shorten or split the article. [Why](api-contract.md#texts-whose-end-is-missing) |
| A sign such as `°` became a word in a note | osTicket cannot store it | Nothing. The plugin writes a readable form and answers `text_changed: true` |

## It does not write

| You see | Cause | What to do |
| --- | --- | --- |
| `STALE_CONTEXT` | Somebody changed the ticket after you read it | Read the ticket again, then decide again |
| `BUSY` | Another call works on the ticket, or two searches are running | Wait the seconds in `Retry-After` |
| `KEY_NOT_ALLOWED` | The reading key was used for an approved action, or the other way round | [Which key for what](api.md#overview) |
| `FEATURE_DISABLED` for replies or changes | They are off after the installation | [Approved actions](configuration.md#approved-actions). Replies also need the hold field |
| `"stored": "unknown"` | The connection or PHP stopped in the middle | Look into the ticket first. Do not repeat blindly |

## The settings page or setup.php stops

| You see | What to do |
| --- | --- |
| The page does not save | [Messages when saving](configuration.md#messages-when-saving). Is there exactly one active instance, and is the plugin itself active? |
| `setup: PHP … is too old` | Use PHP 8.1 or later. Several versions side by side: `sudo php8.3 setup.php check` |
| `setup: there is no command "…"` | [The commands](cli.md#setupphp) |
| A line with `X` | Do what stands below it, then run the same command again |
| Anything else from `setup.php` | Do what stands after `Next:`. If it stops at the same point again: `sudo php setup.php remove`, then `install` |

## Read the log

Each call writes one line into the error log of PHP. With Apache on Debian or Ubuntu this is often `/var/log/apache2/error.log`.

```bash
sudo grep "ai-bridge" /var/log/apache2/error.log | tail -5
```

```text
ai-bridge 3f0c9d1b7a2e4c58 notes 409 31ms
```

The parts are: request id, address, status, duration, and sometimes a remark. The request id is also in the answer (`request_id`), so you
can
find the line of one failed call. Texts, names and keys are never in it.

## Ask for help

Open an [issue](https://github.com/JMartynov/osticket-ai-bridge/issues/new/choose) with the `error_code`, the versions of osTicket and PHP,
and what
you did. Never send a key, the address of your server, a name of a customer or the text of a real ticket.
A security problem goes the way in [SECURITY.md](../SECURITY.md).
