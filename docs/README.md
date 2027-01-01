# Documentation of osticket-ai-bridge

The plugin gives other programs a small, safe HTTP interface to osTicket. All pages are for the code in this repository.

## I want to…

| I want to | Page |
| --- | --- |
| Know what I need, and install the plugin | [installation.md](installation.md) |
| See a first answer of the plugin | [quick-start.md](quick-start.md) |
| Connect Claude with a test copy of osTicket | [Installer](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/quick-start.md) |
| Call the plugin from my own program | [api.md](api.md), then the [contract](api-contract.md) |
| Change a setting | [configuration.md](configuration.md) |
| Look up a command or a script | [cli.md](cli.md) |
| Find out why something does not work | [troubleshooting.md](troubleshooting.md) |
| Look up an error code | [errors.md](errors.md) |
| Understand how it works inside | [how-it-works.md](how-it-works.md) |
| Know why it is built this way | [best-practices.md](best-practices.md) |
| Judge the security | [threats.md](threats.md), [SECURITY.md](../SECURITY.md) |
| Change the code | [CONTRIBUTING.md](../CONTRIBUTING.md), [tests and scripts](cli.md#scripts-for-development) |

## All documents

| Document | Contents |
| --- | --- |
| [installation.md](installation.md) | Versions, PHP modules, rights; install with the script or by hand; update and remove |
| [quick-start.md](quick-start.md) | From nothing to the first note, each command with the answer to expect |
| [how-it-works.md](how-it-works.md) | Parts, the way of one call, where data is stored, what protects what |
| [api.md](api.md) | Short overview of every address, each with one `curl` example |
| [api-contract.md](api-contract.md) | The exact contract, version 1.3: every field, limit and rule |
| [openapi.yaml](openapi.yaml) | The same contract for programs (OpenAPI 3.1) |
| [openapi-test.yaml](openapi-test.yaml) | The addresses that exist only on test servers |
| [configuration.md](configuration.md) | Every field of the settings page, and the files and variables that are read |
| [cli.md](cli.md) | `setup.php` and the scripts for development |
| [troubleshooting.md](troubleshooting.md) | What you see, why, and what to do |
| [errors.md](errors.md) | The list of error codes and of warnings |
| [threats.md](threats.md) | What can happen, what protects against it, which test proves it |
| [not-proven-yet.md](not-proven-yet.md) | What nobody has tried so far |
| [correlation-id-note.md](correlation-id-note.md) | Measured: how notes survive osTicket's text cleaning |
| [best-practices.md](best-practices.md) | The reasons behind the design |

Outside of this folder: [README](../README.md), [CHANGELOG](../CHANGELOG.md), [CONTRIBUTING](../CONTRIBUTING.md),
[SECURITY](../SECURITY.md), [AGENTS](../AGENTS.md) (rules for coding agents) and [LICENSE](../LICENSE). Decisions for all repositories are
kept in the [core](https://github.com/JMartynov/support-agent-core/blob/main/docs/adr/README.md).

## The other repositories

| Repository | What it is | Start with |
| --- | --- | --- |
| [support-agent-core](https://github.com/JMartynov/support-agent-core) | Core and the server that Claude talks to | [Documentation](https://github.com/JMartynov/support-agent-core/blob/main/docs/README.md), [overview of all installations](https://github.com/JMartynov/support-agent-core/blob/main/docs/installation.md) |
| [adapter-osticket](https://github.com/JMartynov/adapter-osticket) | The client of this plugin, with an emulator and test servers in Docker | [Documentation](https://github.com/JMartynov/adapter-osticket/blob/main/docs/README.md) |
| [support-agent-osticket-installer](https://github.com/JMartynov/support-agent-osticket-installer) | Sets up everything for a test, this plugin included | [Quick start](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/quick-start.md) |
| [support-agent-osticket-template](https://github.com/JMartynov/support-agent-osticket-template) | Starting point for an own setup | [Documentation](https://github.com/JMartynov/support-agent-osticket-template/blob/main/docs/README.md) |
| [saf-adapter-hs](https://github.com/JMartynov/saf-adapter-hs) | The same for HubSpot; needs no plugin | [Documentation](https://github.com/JMartynov/saf-adapter-hs/blob/main/docs/README.md) |
