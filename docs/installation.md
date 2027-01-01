# Installation

What you need, two ways to install the plugin, and how to update or remove it.
What the other repositories need: [overview in the core](https://github.com/JMartynov/support-agent-core/blob/main/docs/installation.md).

**Use a test copy of osTicket first, and make a backup of its database.** The plugin was tested with made-up data only.

**A copy still knows the addresses of your real customers.** Before you start it, [switch off its e-mail](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/ERRORS.md#a-test-copy-must-not-write-to-real-customers).
`setup.php check` warns about it; the way by hand does not.

## What you need

On the server of osTicket:

| What | Version | Why | How to check | Where to get it |
| --- | --- | --- | --- | --- |
| osTicket | 1.18.5 or 1.17.9 | The plugin runs inside of it | Admin Panel > Dashboard > Information | [osticket.com](https://osticket.com/download/) |
| PHP | 8.1, 8.2, 8.3 or 8.4 | The language of osTicket and of the plugin | `php --version` | The packages of your system, or [php.net](https://www.php.net/downloads) |
| PHP modules `json`, `mbstring` | of the same PHP | The plugin does not work without them | `php -m` | Package `php-mbstring`; `json` is part of PHP 8 |
| PHP module `intl` | of the same PHP | Recommended. Needed for some languages, above all with osTicket 1.16 | `php -m` | Package `php-intl` |
| PHP module `mysqli` on the command line | of the same PHP | Only for `setup.php`: osTicket opens its database | `php -m` | Package `php-mysql` |
| HTTPS | | The key must not travel readable | The address begins with `https://` | Your web server |
| Free space | 20 MB | Only checked by `setup.php` | `df -h` | |

osTicket **1.18.1 and 1.16.6** were tested too. They get no security fixes any more: update them if you can.
Other versions: the plugin answers, but `/health` warns with `osticket_version_untested`, and customer replies and field changes
stay off. `setup.php` accepts the series 1.16, 1.17 and 1.18 and refuses all others.

The web server and the command line can use **different** PHP versions and modules. Check both. `/health` shows the version that
the web server uses.

On the computer that calls the plugin, for a first try: `curl` (`curl --version`). To connect Claude you need more; see the
[installer](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/installation.md#what-you-need).

Only for work on the code:

| Program | Needed for |
| --- | --- |
| Git, and Bash with `tar` and `sha256sum` | The source, and the shell tests. On Windows, Git Bash has all of them |
| PHP 8.1 or later, or Docker | The unit tests |
| Docker and Python, in adapter-osticket | The tests on a real osTicket: [its installation](https://github.com/JMartynov/adapter-osticket/blob/main/docs/installation.md) |
| [pre-commit](https://pre-commit.com) | Optional: quick checks before each commit |

## Operating systems

| System | State |
| --- | --- |
| Linux, in containers made from PHP's official images with Apache and MariaDB | Tested |
| Linux with Nginx and PHP-FPM | Tested with osTicket 1.18.5, by the installer's tests |
| MySQL, other plugins, other languages | [Not tested](not-proven-yet.md) |
| osTicket on Windows or macOS | Not tested |

## Accounts and rights

| You need | For | Who gives it |
| --- | --- | --- |
| A shell on the server, with `sudo` | `setup.php`, or to copy the folder | The administrator of the server |
| An administrator account in osTicket | The way by hand, and the settings page | The administrator of osTicket |
| The address of the calling computer, **as the server sees it** | The list of allowed addresses | Give it with `--allow`. Without it `setup.php` asks; it can propose the address of your SSH connection only if `sudo` passes it on, which it normally does not |

The plugin itself works as an account of osTicket, the **bot account**. `setup.php` makes one without any permission and without a
password. By hand you make it yourself. It never needs the right to delete.

## Get the files

There is no finished release yet. Take the source:

```bash
git clone https://github.com/JMartynov/osticket-ai-bridge.git
```

Nothing else has to lie next to this folder. Copy two folders to the server, so that they lie like this:

```text
ai-bridge-setup/
├── setup.php          all files of the folder installer/
├── program.php
├── versions/
└── ai-bridge/         the folder include/plugins/ai-bridge
```

Bash, and the same in PowerShell:

```bash
mkdir ai-bridge-setup
cp -r osticket-ai-bridge/installer/. ai-bridge-setup/
cp -r osticket-ai-bridge/include/plugins/ai-bridge ai-bridge-setup/
rm -r ai-bridge-setup/ai-bridge/dev-only
scp -r ai-bridge-setup admin@helpdesk.example.com:
```

```powershell
New-Item -ItemType Directory ai-bridge-setup
Copy-Item -Recurse osticket-ai-bridge\installer\* ai-bridge-setup
Copy-Item -Recurse osticket-ai-bridge\include\plugins\ai-bridge ai-bridge-setup
Remove-Item -Recurse ai-bridge-setup\ai-bridge\dev-only
scp -r ai-bridge-setup admin@helpdesk.example.com:
```

`dev-only` contains test tools. It does not belong on a helpdesk, so remove it. Without it the folder is the same as in the
archive that [`build_release.sh`](cli.md#build_releasesh) makes.

Check: `ls ai-bridge-setup` on the server shows `ai-bridge`, `program.php`, `setup.php` and `versions`.

## Way 1: with the script

> **Warning.** `setup.php` runs as administrator and loads **osTicket's own files**. Whoever can change a file of osTicket could
> run commands as administrator this way. Use it only on a test server that you trust.

On the server:

```bash
cd ai-bridge-setup
sudo php setup.php check
```

`check` changes nothing. It shows one line for each point: `ok`, `!` (a warning) or `X` (a problem, with what to do). Go on
when the last line is `Everything is ready. Next: install`.

```bash
sudo php setup.php install --allow 192.0.2.10
```

`192.0.2.10` stands for the computer that will call the plugin. The script shows what it will add and asks once. At the end it
prints a **connection code**, which contains the address and the key. It is shown only once; treat it like a password.

Check: run `sudo php setup.php check` again. Its last line is now
`The plugin is installed. For a new connection code: new-code`.

All options: [cli.md](cli.md#setupphp).

## Way 2: by hand

1. In osTicket, make a **staff account for the bot**, with a role that has only the rights it needs. Give it access to the
   departments whose tickets may be read. Tickets of other departments do not exist for the plugin.
2. Copy the folder `ai-bridge` (without `dev-only`) into osTicket's folder `include/plugins/`. The web server needs to read it, not
   to write into it.
3. **Admin Panel > Manage > Plugins > Add New Plugin**: install *AI Bridge*. In osTicket 1.17 and later, also add **one** instance.
   Set the instance and the plugin to active.
4. Make a key outside of osTicket:

   ```bash
   openssl rand -hex 32
   ```

5. On the settings page enter the bot account, the key as *Reading key*, and the address of the caller as *Allowed addresses*.
   osTicket stores only a hash of the key, so keep the key in the password store of the caller.
   Every field: [configuration.md](configuration.md).

Check: [the first call](quick-start.md#2-ask-whether-it-works).

After both ways, HTTPS is required, and customer replies and field changes are off.

## Update, go back, remove

| | With the script | By hand |
| --- | --- | --- |
| **Update** | Copy the new folders to the server, then `sudo php setup.php install`. It copies the files again and keeps the settings | Replace the folder `ai-bridge` |
| **Go back** | The same with the older folders | The same with the older folder |
| **Remove** | `sudo php setup.php remove` | Delete the plugin in the Admin Panel, then the folder |

After an update, `bridge_version` in `/health` is the new version. The number in the Admin Panel can stay the old one.

**What stays:** notes, replies and changes in tickets, and what the log of the web server already has. The plugin has no tables of its own.
By hand, the bot account also stays until you delete it. The script leaves its folder, with `setup.log`; delete it yourself.
