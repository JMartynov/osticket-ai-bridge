# osticket-ai-bridge

A thin, transparent **PHP plugin for osTicket 1.16.6, 1.17.9, 1.18.1 and 1.18.5** (PHP 8.1 to 8.4) that gives the Support Agent Framework what
the stock osTicket API lacks: incremental reads and search of tickets, threads, events, FAQ, canned responses, the department
ACL matrix and ticket versions, plus safe writes: **internal notes**, and, switched off after installation, customer
replies and field changes that a person approved. It does not modify osTicket core and has **no delete methods**.
osTicket 1.16.6 and 1.18.1 are no longer maintained and have known vulnerabilities; an update is recommended.

> **Status:** version 1.3.0, tested on local stands of all four osTicket versions with made-up data only.
> It has not been used with a real helpdesk yet.
> Its only client is the [adapter-osticket](https://github.com/JMartynov/adapter-osticket) plugin (ADR-012), which also ships an emulator of this API.
>
> Licence: **GPL-2.0**, kept strictly separate from the MIT-licensed `support-agent-core`; the two talk only over
> HTTP/JSON.

## What you can do with it

| You want to | Start here |
| --- | --- |
| Connect Claude with a **test copy** of osTicket, with one line | [Installer](https://github.com/JMartynov/support-agent-osticket-installer) |
| Install only the plugin | [Installation](#installation) |
| Write your own program that reads tickets and writes notes | [API](docs/api-contract.md) |
| Understand an error | [All errors and what helps](docs/errors.md) |

Not there? [Report it](https://github.com/JMartynov/osticket-ai-bridge/issues/new/choose), without keys and without text of real tickets.

## How it fits

```
osTicket ── include/plugins/ai-bridge (this repo, PHP, GPL-2.0)
        ▲                     │ HTTP/JSON (API key + IP allowlist)
        │                     ▼
  stock Ticket API     adapter-osticket plugin (Python) → support-agent-core
```

- Reads are plain `SELECT` statements in one class (`lib/db.php`) and change nothing in osTicket.
- Writes go through the stock Ticket/Thread API (`Ticket::postNote` as the configured bot staff account), never raw SQL.
- Every note carries a correlation ID, so a repeated request returns the existing note instead of creating a duplicate.
- Optimistic concurrency: a stale `expected_version` returns `409 STALE_CONTEXT`.

## Installation

Try it on a copy of the helpdesk first, and make a backup of the database.

**With one command.** Copy the folders `installer` and `include/plugins/ai-bridge` into one folder on the server, so that
`ai-bridge` lies next to `setup.php`, and run `sudo php setup.php install`. It looks at everything first and says what is
missing. Then it installs the plugin, an account without any permission, and a reading key. `check` changes nothing, `remove`
takes everything back. What differs between the versions of osTicket is in one file each, in `installer/versions/`.

**By hand:**

1. In osTicket, create a **staff account for the bot**, with a role that has only the rights it needs, and give it access
   to the departments whose tickets the framework may see. Tickets of other departments do not exist for the bridge.
2. Copy the folder `ai-bridge` from the release archive into osTicket's `include/plugins/` folder.
3. **Admin Panel → Manage → Plugins → Add New Plugin**: install *AI Bridge*. In osTicket 1.17 and later also add **one**
   instance. Set the instance and the plugin to active.
4. Make two different keys outside osTicket, for example with `openssl rand -hex 32`, and enter them on the settings
   page with the id of the bot account and the addresses that may call. osTicket stores only hashes of the keys, so keep
   the keys in the secret store of the client.
5. Call `GET /api/ai-bridge/v1/health` with the reading key. It names the version, what is possible, and warnings.

**Address under Apache.** The short address works through osTicket's own file `api/.htaccess`. Do not change that file:
the plugin adds no rules, so osTicket's `/api/tickets.json` is not affected. If the web server does not use the file, call
`/api/http.php/ai-bridge/v1/…`, which always works, and give the client this address.

After installation nobody can call the bridge, HTTPS is required, and customer replies and field changes are off. All
settings: [docs/api-contract.md](docs/api-contract.md), section 3.

With osTicket 1.16.6, install PHP's `intl` module if it is missing (`/health` then warns with `intl_missing`): without it,
replies with some characters are refused.

**Behind a reverse proxy**, set `TRUSTED_PROXIES` in osTicket's `ost-config.php` to the addresses of the proxy, never to
`*`. The proxy must replace `X-Forwarded-Proto` and append the caller to `X-Forwarded-For`. Without this setting the
bridge sees the proxy as the caller, and `/health` warns with `proxy_not_declared`.

**Changing a key:** enter the new key as the "next" key, switch the client, then move it to the normal field and empty
the "next" field. **Update:** replace the folder. **Removal:** delete the plugin in the Admin Panel, then the folder.
The plugin has no tables of its own; notes and replies it wrote stay in the tickets.

Release archives are built by `scripts/build_release.sh`, which always excludes `dev-only/`, `.github/`, tests and
`.git/`, ships `LICENSE` and `README.md` inside the archive, and writes a `.sha256` checksum file. For a version tag,
`.github/workflows/release.yml` first runs the syntax check and the unit tests with every supported PHP version, then builds
the archive, and only then makes a draft release. The job that makes the draft is the only one that may write, and it runs
nothing of this repository: a changed script or a changed action of the build cannot publish anything by itself.

## Security rules

- Two keys in `X-API-Key`, stored as hashes and compared with `hash_equals`: one for reading and notes, one for approved
  actions. An IP allowlist; empty means nobody.
- Banned in production code (`api/`, `lib/`): `DROP`, `TRUNCATE`, `DELETE FROM ost_ticket` / `ost_thread_entry`,
  direct INSERT/UPDATE on ticket tables, `eval`, `shell_exec`, `exec`, `system`, `unserialize`.
- Database access is allowed only in `lib/db.php`; `scripts/check_php_safety.sh` checks this and the list above.
- `dev-only/` (test data and test setup) is never in a release. On a stand it answers `404` unless `OSTICKET_TEST_MODE=1`,
  a separate test key is set and the caller is on a loopback or private network.
- No code is copied from osTicket or from other plugins.

## Tests

| Test | Command |
| --- | --- |
| Safety rules, release archive, CI settings | `scripts/check_php_safety.sh`, `tests/release_test.sh`, `tests/workflow_test.sh`, `tests/threats_test.sh` |
| Classes that do not need osTicket | `php tests/unit/run.php` |
| The setup script, on an original osTicket, with each fault once | in support-agent-osticket-installer: `python -m pytest -m clean` |
| Everything on a real osTicket, in Docker | in adapter-osticket: `python docker/stand.py bridge <version>` with `OST_BRIDGE_PATH` set to `include/plugins/ai-bridge` |

## Documentation

| Document | What it covers |
| --- | --- |
| [docs/api-contract.md](docs/api-contract.md) | The HTTP/JSON contract, version 1: keys, text rules, all endpoints with examples, errors, test-only endpoints |
| [docs/openapi.yaml](docs/openapi.yaml), [docs/openapi-test.yaml](docs/openapi-test.yaml) | The same as OpenAPI 3.1; `tests/unit/test_bridge_contract.py` in adapter-osticket keeps them in step |
| [Decision records](https://github.com/JMartynov/support-agent-core/blob/main/docs/adr/README.md) | Decisions for all repositories of the project; they are kept in the core |
| [docs/threats.md](docs/threats.md) | What can happen, what protects against it, which test proves it |
| [docs/not-proven-yet.md](docs/not-proven-yet.md) | What nobody has tried so far, who settles it and before which event |
| [CHANGELOG.md](CHANGELOG.md), [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) | Changes, how to contribute, how to report a vulnerability |
| [docs/correlation-id-note.md](docs/correlation-id-note.md) | Measured result: how notes and the correlation id survive osTicket's text cleaning in four versions |

## Names and disclaimer

osTicket is a trademark of Enhancesoft; HubSpot is a trademark of HubSpot, Inc. Other names belong to their owners. They are
used only to say what this software works with. This is an independent project: it is not authorized, endorsed or sponsored
by these companies, nor affiliated with them.

This software is given away free of charge, as is and without warranty. The [licence](LICENSE) applies; this text does not limit
the rights that it grants. No support, updates or availability are promised.

The software is made for work with AI. Results can be wrong, incomplete or unsafe and need review by a person before use. It
is not designed for emergencies or for medical, legal, financial or other high-risk decisions. You choose which data goes to an
AI provider.
You are responsible for data protection, your accounts and the terms of the connected services.

Anyone may use, change and share it under the GPL-2.0 licence, privately or in a company.

Copyright (c) 2026 JMartynov and contributors.
