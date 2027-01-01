# osticket-ai-bridge

[![tests](https://github.com/JMartynov/osticket-ai-bridge/actions/workflows/php-ci.yml/badge.svg?branch=main)](https://github.com/JMartynov/osticket-ai-bridge/actions/workflows/php-ci.yml) [![licence: GPL-2.0](https://img.shields.io/badge/licence-GPL--2.0-blue)](LICENSE) [![PHP 8.1 to 8.4](https://img.shields.io/badge/PHP-8.1%20to%208.4-777bb4)](docs/installation.md#what-you-need)

A plugin for osTicket that lets another program, such as an assistant with AI, read tickets and write **internal notes** over HTTP.
It changes no file of osTicket and cannot delete anything.

> **Status:** version 1.3.0, not released yet. Tested on local test servers with osTicket 1.16.6, 1.17.9, 1.18.1 and 1.18.5, PHP 8.1 to 8.4,
> and made-up data only.
> It has not been used with a real helpdesk yet. osTicket 1.16.6 and 1.18.1 are no longer maintained and have known vulnerabilities; an
> update is recommended.

## Which problem do you have?

| Problem | How this helps | Start here |
| --- | --- | --- |
| "I want Claude to help with my tickets" | The installer sets up everything for a **test copy** of osTicket, this plugin included | [Installer](https://github.com/JMartynov/support-agent-osticket-installer) |
| "osTicket's own API can create tickets, but not read them" | 15 addresses for reading: tickets, search, history, articles, attachments | [API in short](docs/api.md) |
| "My program must leave a note, but never twice" | Each note has an id of your choice. Sent again, it is not written again | [Write a note](docs/api.md#post-ticketsidnotes) |
| "An AI must never write to my customers" | The reading key cannot do it. Replies are off and need a second key and a person's approval | [What protects what](docs/how-it-works.md#what-protects-what) |
| "It must not see every department" | It sees only what its own staff account may see | [Settings](docs/configuration.md#access) |
| "It answers with an error" | Every code is explained, with what to do | [Something does not work](docs/troubleshooting.md) |

## Installation

You need:

- osTicket 1.18.5 or 1.17.9, best a **test copy**, with a backup of its database, and with HTTPS
- PHP 8.1 to 8.4 with `mbstring` (and `intl`, recommended)
- a shell with `sudo` on the server, or an administrator account in osTicket to do it by hand

Put the folder `installer` and the plugin into one folder on the server, [as shown here](docs/installation.md#get-the-files). Then:

```bash
sudo php setup.php check                          # looks only, changes nothing
sudo php setup.php install --allow 192.0.2.10     # the address of the computer that will call
```

> **Warning.** `setup.php` runs as administrator and loads osTicket's own files. Whoever can change a file of osTicket could run commands as
> administrator this way. Use it only on a test server that you trust.

At the end it prints a connection code for the installer. After the installation HTTPS is required, only the named address may call, and
customer replies and field changes are off. By hand, update, remove: [docs/installation.md](docs/installation.md).

## Most used commands

Made-up host; `$KEY` is the reading key. The commands are for bash. On Windows use Git Bash: in Windows PowerShell 5.1, `curl` is another command.

```bash
# Does it work?
curl -H "X-API-Key: $KEY" https://helpdesk.example.com/api/ai-bridge/v1/health

# The newest open tickets
curl -H "X-API-Key: $KEY" -H "Content-Type: application/json" -d '{"state": "open", "limit": 5}' \
  https://helpdesk.example.com/api/ai-bridge/v1/tickets/search

# One ticket with its messages
curl -H "X-API-Key: $KEY" https://helpdesk.example.com/api/ai-bridge/v1/tickets/104
```

On the server:

```bash
sudo php setup.php new-code                    # new key; the old one stops working
sudo php setup.php allow --allow 192.0.2.11    # one more computer
sudo php setup.php remove                      # takes everything back; notes stay
```

Step by step to the first note: [quick start](docs/quick-start.md). All commands: [docs/cli.md](docs/cli.md).

## Something does not work

| You see | Do this |
| --- | --- |
| `URL not supported` | Switch on the plugin and exactly one instance of it: Admin Panel > Manage > Plugins |
| A page of osTicket instead of JSON | Use the long address: `/api/http.php/ai-bridge/v1/health` |
| `FORBIDDEN_IP` | Add the address of the caller, as the server sees it: `sudo php setup.php allow --allow ADDRESS` |
| `HTTPS_REQUIRED` behind a proxy | Name the proxy in `TRUSTED_PROXIES` in `ost-config.php`, never `*` |
| `NOT_FOUND` for a ticket that exists | Give the bot account access to its department |
| `STALE_CONTEXT` | Somebody changed the ticket. Read it again, then write |

More: [docs/troubleshooting.md](docs/troubleshooting.md), [all error codes](docs/errors.md). Not there?
[Report it](https://github.com/JMartynov/osticket-ai-bridge/issues/new/choose), without keys and without text of real tickets.

## Documentation

| Document | What it covers |
| --- | --- |
| [Installation](docs/installation.md), [quick start](docs/quick-start.md) | What you need, both ways to install, the first calls |
| [API in short](docs/api.md), [contract](docs/api-contract.md), [OpenAPI](docs/openapi.yaml) | Every address with an example; the exact rules; the same for programs |
| [Configuration](docs/configuration.md), [commands](docs/cli.md) | Every setting; `setup.php` and the scripts for development |
| [Troubleshooting](docs/troubleshooting.md), [error codes](docs/errors.md) | From what you see to what to do |
| [How it works](docs/how-it-works.md), [why it is built this way](docs/best-practices.md) | Parts, the way of one call, reasons |
| [Threats](docs/threats.md), [not proven yet](docs/not-proven-yet.md) | What protects against what, and what nobody has tried |
| [Changes](CHANGELOG.md), [contributing](CONTRIBUTING.md), [security problems](SECURITY.md) | For people who work on it |

The index with every page: [docs/README.md](docs/README.md).

## Related repositories

| Repository | What it is |
| --- | --- |
| [support-agent-core](https://github.com/JMartynov/support-agent-core) | The Support Agent Framework: core and the server for Claude. MIT licence, strictly separate: the two talk only over HTTP |
| [adapter-osticket](https://github.com/JMartynov/adapter-osticket) | The only client of this plugin so far, with an emulator of this API and the tests on a real osTicket |
| [support-agent-osticket-installer](https://github.com/JMartynov/support-agent-osticket-installer) | Connects Claude with a test copy of osTicket |
| [support-agent-osticket-template](https://github.com/JMartynov/support-agent-osticket-template) | Starting point for an own setup |

## Security and privacy

- Two keys, stored only as hashes: one for reading and notes, one for approved actions. A list of allowed addresses; empty means nobody.
- Reading uses only `SELECT`, in one file. Writing goes through osTicket's own functions. A check looks for forbidden commands in the
  source.
- The log has no texts, names, addresses or keys. The plugin has no tables of its own.
- What it reads goes to the program that asks. If that program uses an AI provider, the texts of tickets go there too.
- Found a security problem? Not into an issue, please: [SECURITY.md](SECURITY.md).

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
