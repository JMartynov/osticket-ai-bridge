# How it works

osTicket's own API can create tickets, but not read them. This plugin adds addresses for reading tickets and for writing internal notes, and
nothing else.
It changes no file of osTicket and has no tables of its own.

## The parts

```mermaid
flowchart LR
  client["Calling program<br>adapter-osticket"] -->|"HTTPS, JSON, key"| web["Web server"]
  web --> api["osTicket<br>api/http.php"]
  api --> router["router.php<br>checks the caller"]
  router --> end1["endpoints.php<br>reading.php"]
  end1 -->|"only SELECT"| db[("Database<br>of osTicket")]
  end1 -->|"write.php"| own["osTicket's own functions<br>postNote, postReply"]
  own --> db
  router --> log["Error log of PHP<br>one line, no texts"]
```

| Part | Source | Task |
| --- | --- | --- |
| Entry | [`class.AiBridgePlugin.php`](../include/plugins/ai-bridge/class.AiBridgePlugin.php) | Tells osTicket: addresses below `/ai-bridge/v1` belong to the plugin |
| Settings | [`config.php`](../include/plugins/ai-bridge/config.php), [`lib/settings.php`](../include/plugins/ai-bridge/lib/settings.php) | The settings page; checks what is entered |
| Caller | [`api/router.php`](../include/plugins/ai-bridge/api/router.php), [`lib/network.php`](../include/plugins/ai-bridge/lib/network.php), [`lib/keys.php`](../include/plugins/ai-bridge/lib/keys.php) | Address, HTTPS and key |
| Addresses | [`api/endpoints.php`](../include/plugins/ai-bridge/api/endpoints.php), [`api/reading.php`](../include/plugins/ai-bridge/api/reading.php) | The list of addresses, with the keys that may use each |
| Input | [`lib/input.php`](../include/plugins/ai-bridge/lib/input.php) | Every value is checked; unknown fields are refused |
| Visible tickets | [`lib/bot.php`](../include/plugins/ai-bridge/lib/bot.php), [`lib/tickets.php`](../include/plugins/ai-bridge/lib/tickets.php) | What the bot account may see, and the version of a ticket |
| Database | [`lib/db.php`](../include/plugins/ai-bridge/lib/db.php) | The only file that talks to the database. Only reading, and named locks |
| Writing | [`lib/write.php`](../include/plugins/ai-bridge/lib/write.php), [`lib/notes.php`](../include/plugins/ai-bridge/lib/notes.php), [`lib/metadata.php`](../include/plugins/ai-bridge/lib/metadata.php), [`lib/replies.php`](../include/plugins/ai-bridge/lib/replies.php) | Lock, compare, write once, read back |
| Errors and log | [`lib/api_error.php`](../include/plugins/ai-bridge/lib/api_error.php), [`lib/log.php`](../include/plugins/ai-bridge/lib/log.php) | Fixed texts without data |
| Setup | [`installer/`](../installer/setup.php) | Installs and removes the plugin; not part of it |

## The way of one call

**1. osTicket** receives the call and hands it to the plugin. If the plugin is off, osTicket itself answers "URL not supported".

**2. The router** checks in this order, and stops at the first "no":

1. Is the address of the caller allowed? Otherwise `FORBIDDEN_IP`
2. HTTPS? Otherwise `HTTPS_REQUIRED`
3. Is the key right? Otherwise `UNAUTHORIZED`
4. Does the address exist, and is the method right? `NOT_FOUND`, `METHOD_NOT_ALLOWED`
5. May this key do that? `KEY_NOT_ALLOWED`
6. Is there exactly one active instance, a bot account, and is the function on? `FEATURE_DISABLED`
7. Is the content right? `INVALID_REQUEST`, `PAYLOAD_TOO_LARGE`, `VALIDATION_ERROR`

So somebody without a key learns nothing about the helpdesk.

**3. Reading** happens with plain `SELECT` statements. Every one is limited to the tickets that the bot account may see. A ticket that it
may
not see looks exactly like one that does not exist.

**4. The answer** is JSON with the id of the request. One line goes into the log.

## Writing one note

1. The plugin takes a lock for this ticket and waits at most 5 seconds for it. Otherwise `BUSY`.
2. It looks for the `correlation_id`. Is the note there already? Then it answers with that note and writes nothing.
3. It compares the version. Did the ticket change? `STALE_CONTEXT`, nothing is written.
4. It replaces characters that osTicket would lose, and writes once through osTicket's own function `postNote`, without mails.
5. It reads the note back and answers.

The order of 2 and 3 matters: a repeated call must find its first result, although that result changed the version.

Replies to customers go the same way, with more checks: the whole conversation, the recipient, the time limit of the approval and the hold
field. They are off after the installation.

The lock stops two calls of the plugin at the same time. It does not stop a customer or a colleague who writes at the same moment. The
answer
of a reply says so with `crossed`.

## Where data is stored

| Data | Place |
| --- | --- |
| Settings | In osTicket's database, with the settings of all plugins. Keys only as hashes |
| Notes, replies, changes | In the tickets, as if a person had made them in the name of the bot account |
| The id of a note | The last line of the note: `[ref:…]`. This is [how it is found again](correlation-id-note.md) |
| Log | The error log of PHP: time, request id, address, status, duration. No texts, names, addresses or keys |
| Anything else | Nowhere. No tables, no cache, no copies of tickets |

## What protects what

| Danger | Protection |
| --- | --- |
| A stranger calls the plugin | List of addresses, HTTPS, key. After the installation nobody may call |
| A key is stolen from the database | Only hashes are there |
| The program with the AI wants to write to customers | It holds only the reading key. Replies need the action key, which belongs to another process |
| Two notes after a lost connection | The `correlation_id` |
| A note about an old state | The version of the ticket |
| The AI sees too much | Rights of the bot account; fields are only sent if an administrator names them |
| Something is deleted | There is no function for it, and a test looks for such words in the source |

The whole list, with the test for each line: [threats.md](threats.md). What nobody has tried yet: [not-proven-yet.md](not-proven-yet.md).

## The other side

The client is [adapter-osticket](https://github.com/JMartynov/adapter-osticket/blob/main/docs/how-it-works.md), a part of the
[Support Agent Framework](https://github.com/JMartynov/support-agent-core/blob/main/docs/how-it-works.md). It is under the MIT licence, the
plugin under GPL-2.0. They share no code and talk only over HTTP.
