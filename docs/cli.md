# Commands

The plugin itself has no commands: it answers over HTTP, see [api.md](api.md). This page is about `setup.php`, which installs it, and about
the scripts for development.

## setup.php

Runs on the server of osTicket, in the folder that contains `setup.php` and `ai-bridge`
([how to get this folder](installation.md#get-the-files)). Source: [`installer/`](../installer/program.php).

> **Warning.** The script runs as administrator and loads **osTicket's own files**. Whoever can change a file of osTicket could run commands
> as administrator this way. Use it only on a test server that you trust.

```text
php setup.php COMMAND [options]
```

| Command | What it does | Asks first? |
| --- | --- | --- |
| `check` | Looks at the server and changes nothing | – |
| `install` | Installs the plugin, a bot account and a reading key, then prints a connection code. Run again: repairs or updates the files and keeps the settings | Yes |
| `new-code` | Makes a new reading key. The old connection code stops working at once, and so does a prepared successor key | No |
| `allow` | Adds an address that may connect | No |
| `remove` | Takes away everything that `install` made. Notes in tickets stay | Yes |
| `help`, `--help`, `-h` | Shows the commands and options | – |

| Option | Value | For | Without it |
| --- | --- | --- | --- |
| `--web-root FOLDER` | The folder with osTicket's `main.inc.php` | all | The usual places are tried, such as `/var/www/html` and `/var/www/osticket` |
| `--allow ADDRESS` | Address or network of the calling computer; several with commas, or repeat the option. At most a `/16` (IPv4) or `/48` (IPv6) | `install`, `allow` | The script asks. It proposes the address of your SSH connection if it can see it; `sudo` normally hides it |
| `--department NAME` | Department whose tickets may be seen; repeat it for more | `install` | Only the default department of osTicket |
| `--email ADDRESS` | Address of the bot account. osTicket wants one; nothing is sent to it | `install` | `support-agent@` and the host of osTicket |
| `--plain-http` | – | `check`, `install` | A helpdesk without HTTPS is a problem. Only for a test on one computer |
| `--yes` | – | all | The script asks before it changes something |

| Exit code | Meaning |
| --- | --- |
| 0 | Done |
| 1 | Stopped. The text says why, and after `Next:` what to do |
| 2 | No command, or one that does not exist |

Examples:

```bash
sudo php setup.php check --web-root /srv/osticket
sudo php setup.php install --allow 192.0.2.10 --department Support --department "Level 2"
sudo php setup.php allow --allow 192.0.2.11
sudo php setup.php new-code
sudo php setup.php remove --yes
```

What a successful `install` prints, shortened (from the source, with made-up values):

```text
Looking at osTicket at https://helpdesk.example.com
  ok  osTicket 1.18.5
  ok  PHP 8.3.14
  ok  osTicket uses HTTPS

This will be added:
  - the plugin in /var/www/html/include/plugins/ai-bridge
  - the agent "support-agent" without a password and without permissions
  - it sees tickets of: Support
  - connections only from: 192.0.2.10
Customer replies and changes of tickets stay off.
Continue? [y/N] y

  ok  The files of the plugin are copied and complete
  ok  A role without any permission is there
  ok  The agent "support-agent" is there, without a password
  ok  The settings are stored, the key only as a hash

Connection code. Treat it like a password: it is shown only once.

  saf1.FAKE_connection_code

Next: paste it into the setup program on the computer with Claude.
```

The last line of `check` says what comes next:

| Last line | Meaning |
| --- | --- |
| `Everything is ready. Next: install` | The plugin can be installed |
| `An installation was started and not finished. To go on: install` | Finished steps are not repeated |
| `The files of the plugin are not those of this package. To repair or update them: install` | The settings stay |
| `The plugin is installed. For a new connection code: new-code` | All is well |

The script never prints an error without a next step. Its messages are also explained in the
[guide of the installer](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/ERRORS.md).

## Scripts for development

Run them in the folder of this repository, with Bash. On Windows use Git Bash.

| Script | Arguments | What it does |
| --- | --- | --- |
| [`scripts/build_release.sh`](../scripts/build_release.sh) | `[FOLDER]`, otherwise `dist/` | Makes the archive of the plugin and its checksum |
| [`scripts/check_php_safety.sh`](../scripts/check_php_safety.sh) | `[FOLDER]`, otherwise the plugin | Looks for forbidden words such as `DROP` or `exec`, and for database access outside of `lib/db.php` |
| [`tests/release_test.sh`](../tests/release_test.sh) | – | The archive is complete and has no test tools; the safety check finds bad examples |
| [`tests/workflow_test.sh`](../tests/workflow_test.sh) | – | Rules for the workflows on GitHub |
| [`tests/threats_test.sh`](../tests/threats_test.sh) | – | Each line of [threats.md](threats.md) names a test that exists |
| [`tests/docs_test.sh`](../tests/docs_test.sh) | – | The documents name every address, setting, command, option and error code of the source |
| [`tests/unit_test.sh`](../tests/unit_test.sh) | – | The unit tests, with PHP of this computer or else in Docker |
| [`tests/unit/run.php`](../tests/unit/run.php) | – | The unit tests themselves: `php tests/unit/run.php` |
| [`tests/stand/run_note_probe.sh`](../tests/stand/run_note_probe.sh) | Version, such as `1.18.5` | Measures in a running test server how osTicket stores notes |

All of them end with 0 if everything is right, and with another number if not.

### build_release.sh

```bash
bash scripts/build_release.sh
```

```text
1c6825ba…91d7 *ai-bridge-1.3.0.tar.gz
/home/you/osticket-ai-bridge/dist/ai-bridge-1.3.0.tar.gz
```

The archive contains the folder `ai-bridge` without `dev-only` and hidden files, with the licence and the README. `setup.php` is **not** in
it;
it comes with the [installer](https://github.com/JMartynov/support-agent-osticket-installer).

For a version tag, [`release.yml`](../.github/workflows/release.yml) first runs the syntax check and the unit tests with every supported PHP
version, then builds the archive, and only then makes a draft release. The job that makes the draft is the only one that may write, and it
runs nothing of this repository: a changed script or action of the build cannot publish anything by itself. It
[has not run yet](not-proven-yet.md).

### The quick checks

```bash
bash scripts/check_php_safety.sh
bash tests/release_test.sh
bash tests/workflow_test.sh
bash tests/threats_test.sh
bash tests/docs_test.sh
```

```text
php safety: ok
release archive PASS
PHP safety PASS
workflows PASS
threats PASS
docs PASS
```

The unit tests print one line for each test, `ok` or `FAIL`, and the number at the end.

Tests on a real osTicket are in [adapter-osticket](https://github.com/JMartynov/adapter-osticket/blob/main/docs/cli.md):

```bash
export OST_BRIDGE_PATH=/home/you/osticket-ai-bridge/include/plugins/ai-bridge
python docker/stand.py bridge 1.18.5
```

The tests of `setup.php`, on an original osTicket and with each fault once, are in the
[installer](https://github.com/JMartynov/support-agent-osticket-installer/blob/main/docs/cli.md#tests): `python -m pytest -m clean`.
